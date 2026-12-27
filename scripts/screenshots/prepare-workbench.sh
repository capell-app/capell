#!/usr/bin/env bash

set -euo pipefail

REPOSITORY_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
APP_URL="${CAPELL_FRONTEND_URL:-http://127.0.0.1:8145}"
# The runner's isolated origin is rendered into the page URL badge and slug
# field. Direct marketing-App origins are not accepted screenshot evidence.
DISPLAY_URL="${CAPELL_SCREENSHOT_DISPLAY_ORIGIN:-https://capell.example}"
DATABASE_PATH="${REPOSITORY_ROOT}/workbench/database/screenshots.sqlite"

cd "${REPOSITORY_ROOT}"

# Everything below rewrites the shared Testbench skeleton. Keep a pristine copy so
# the caller can restore it with testbench-skeleton.sh once the capture is done.
bash "${REPOSITORY_ROOT}/scripts/screenshots/testbench-skeleton.sh" snapshot

mkdir -p "$(dirname "${DATABASE_PATH}")"
# composer's post-autoload-dump deletes the testbench skeleton's migrations
# directory, so a run straight after `composer install` has nowhere to publish
# vendor migrations to and the install aborts at the publish step.
mkdir -p "${REPOSITORY_ROOT}/vendor/orchestra/testbench-core/laravel/database/migrations"
# `session:table` and `notifications:table` generate a migration into whichever
# migration directory is registered, and those generated files persist across
# runs. Clear them from the generated locations only — the previous version of
# this cleanup globbed workbench/database/migrations, which also deleted two
# TRACKED workbench migrations on every run and left the tree dirty.
#
# sessions is not regenerated at all any more: every Laravel 11+ skeleton
# creates it inside 0001_01_01_000000_create_users_table.php, and
# PrepareEnvironmentAction now detects that instead of generating a duplicate
# that failed with "table sessions already exists".
for generated_migration_directory in \
    "${REPOSITORY_ROOT}/vendor/orchestra/testbench-core/laravel/database/migrations" \
    "${REPOSITORY_ROOT}/workbench/database/migrations"; do
    [[ -d "${generated_migration_directory}" ]] || continue

    find "${generated_migration_directory}" -maxdepth 1 -type f \
        \( -name '*_create_notifications_table.php' -o -name '*_create_sessions_table.php' \) \
        -delete
done
# The skeleton's Vite config below imports vendor/capell-app/frontend, and in a
# monorepo checkout no Composer install ever puts the frontend package there:
# it is the checkout's own packages/frontend. A fresh worktree therefore failed
# to resolve the workbench Vite config until someone linked it by hand. Link it
# relatively so the link stays inside whichever checkout owns it, and leave any
# existing directory or link (a real install) untouched.
FRONTEND_PACKAGE_LINK="${REPOSITORY_ROOT}/vendor/capell-app/frontend"
if [[ -d "${REPOSITORY_ROOT}/packages/frontend" && ! -e "${FRONTEND_PACKAGE_LINK}" && ! -L "${FRONTEND_PACKAGE_LINK}" ]]; then
    mkdir -p "${REPOSITORY_ROOT}/vendor/capell-app"
    ln -s ../../packages/frontend "${FRONTEND_PACKAGE_LINK}"
fi

# IntegrateViteInputsAction resolves base_path('vite.config.{js,mjs,ts}') and
# throws when none is found. Under Testbench, base_path() is the generated
# Orchestra skeleton, which ships no Vite config at all, so create one that
# already references capellViteInputs and the install step short-circuits
# instead of trying to rewrite it.
cat > "${REPOSITORY_ROOT}/vendor/orchestra/testbench-core/laravel/vite.config.js" <<'VITE_CONFIG'
import { capellViteInputs } from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js';

export default {
    build: {
        rollupOptions: {
            input: capellViteInputs(import.meta.dirname),
        },
    },
};
VITE_CONFIG

# Testbench omits the application npm manifest required by frontend preparation.
# Seed the laravel/laravel v13.10.1 package.json (source commit
# 5aad4ddf34d5e21dfe6b4c07eeac67d5bd5e08b0) only when absent. Its `build` script is
# replaced with a no-op: the skeleton has no node_modules and no vendor/capell-app,
# so `vite build` cannot run there, and the capture CSS is compiled by
# build-filament-theme-css.mjs and build-frontend-theme-css.mjs below instead.
TESTBENCH_PACKAGE_JSON="${REPOSITORY_ROOT}/vendor/orchestra/testbench-core/laravel/package.json"
if [[ ! -e "${TESTBENCH_PACKAGE_JSON}" && ! -L "${TESTBENCH_PACKAGE_JSON}" ]]; then
    cp "${REPOSITORY_ROOT}/scripts/screenshots/laravel-v13.10.1-package.json" "${TESTBENCH_PACKAGE_JSON}"
fi

rm -f "${DATABASE_PATH}"
touch "${DATABASE_PATH}"

# Keep the host main php.ini and extension paths; append fixture memory settings.
unset PHPRC
if [[ -n "${PHP_INI_SCAN_DIR:-}" ]]; then
    export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR}:${REPOSITORY_ROOT}/workbench/php"
else
    export PHP_INI_SCAN_DIR=":${REPOSITORY_ROOT}/workbench/php"
fi
export APP_URL
# capell:install refuses --force in production because it deletes all data. This database is
# disposable, so it is prepared as a local application. The capture still serves it in
# production mode, through screenshots.config.mjs.
export APP_ENV=local
export APP_DEBUG=false
export CAPELL_SCREENSHOT_DISPLAY_ORIGIN="${DISPLAY_URL}"
export APP_KEY='base64:/MjiNkPfjAngJBfuMDsnFBxDynZGOKk3O6P0u0MhvJE='
export DB_CONNECTION=sqlite
export DB_DATABASE="${DATABASE_PATH}"
# Laravel lets DB_URL win over the two lines above. Empty it rather than unset it, so that neither the
# caller's shell nor an .env file can point --force at a real database.
export DB_URL=
export CACHE_STORE=array
export SESSION_DRIVER=array
export QUEUE_CONNECTION=sync
export DEBUGBAR_ENABLED=false
export BLAZE_DEBUG=false
export CAPELL_FRONTEND_PUBLIC_VIEW_QUERY_GUARD_ENABLED=false
export CAPELL_MARKETPLACE_URL="${APP_URL}/api/v1"
export CAPELL_MARKETPLACE_WEB_URL="${APP_URL}"

# testbench.yaml already registers the package's admin panel. Left alone, the
# installer scaffolds a second panel with the same id and a different middleware
# stack, and the runtime then refuses every panel route. An application provider
# that inherits the package panel keeps one stack and stops the scaffold.
PANEL_PROVIDER_DIR="${REPOSITORY_ROOT}/vendor/orchestra/testbench-core/laravel/app/Providers/Filament"
mkdir -p "${PANEL_PROVIDER_DIR}"
cat > "${PANEL_PROVIDER_DIR}/AdminPanelProvider.php" <<'PANEL_PROVIDER'
<?php

declare(strict_types=1);

namespace App\Providers\Filament;

class AdminPanelProvider extends \Capell\Admin\Providers\Filament\AdminPanelProvider {}
PANEL_PROVIDER

php scripts/configure-testbench-runtime-role.php

# Name the packages. Without them the installer takes the default site type and downloads its
# packages with Composer, which rewrites this checkout's vendor/.
php vendor/bin/testbench capell:install \
    --force \
    --demo \
    --packages=capell-app/admin,capell-app/frontend,capell-app/marketplace \
    --theme=none \
    --url="${DISPLAY_URL}" \
    --admin-email=admin@example.com \
    --no-interaction

# capell:install gives the administrator a generated password, but the capture runner signs in
# through the login form with the `admin` profile in screenshots.config.mjs. Testbench has no
# tinker, so set that profile's password on the disposable screenshot database directly.
# shellcheck disable=SC2016 # PHP code, expanded by PHP
php -r '
$pdo = new PDO("sqlite:" . $argv[1]);
$statement = $pdo->prepare("UPDATE users SET password = ? WHERE email = ?");
$statement->execute([password_hash("password", PASSWORD_BCRYPT), "admin@example.com"]);
if ($statement->rowCount() !== 1) {
    throw new RuntimeException("The screenshot administrator admin@example.com was not created.");
}
' "${DATABASE_PATH}"

# capell:install publishes Filament's CSS and JS as a side effect. Ask for them
# explicitly so a change to the install pipeline cannot leave captures unstyled.
php vendor/bin/testbench filament:assets

# The admin panel resolves its theme through Vite
# (viteTheme('resources/css/filament/admin/theme.css', 'build/filament')), and a
# Filament theme REPLACES the published app.css. Compile a real theme bundle so
# admin captures are actually styled — a stub theme.css renders every admin
# page without panel CSS and the runner's stylesheet guard aborts the capture.
node scripts/screenshots/build-filament-theme-css.mjs

# The frontend installer generates a Tailwind input under resources/css, but a
# browser cannot load that source path directly. Compile it to a stable public
# fixture asset before the frontend screenshot seed binds the default theme to
# it. This does not turn generated CSS into route-backed screenshot evidence.
node scripts/screenshots/build-frontend-theme-css.mjs

# This run rewrote the shared Testbench skeleton under vendor/. Leave a marker so
# `composer preflight` refuses to run tests against it until the skeleton is
# restored with `composer reinstall orchestra/testbench-core --no-scripts`.
touch "${REPOSITORY_ROOT}/vendor/orchestra/testbench-core/laravel/.capell-workbench-prepared"
