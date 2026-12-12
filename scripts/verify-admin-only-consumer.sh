#!/usr/bin/env bash

# Installs Capell Core and Admin into a fresh Laravel host with the Frontend
# package absent, then creates and publishes a page and opens the admin screens,
# so a team can use Capell's admin and data with its own frontend.
#
# This has to be a separate consumer: inside this monorepo every package is
# autoloaded, so no test here can observe Frontend being absent.
#
# The free API package is not covered: it requires Layout Builder, which
# requires Frontend.
#
# Requires network access for Composer:
#   bash scripts/verify-admin-only-consumer.sh

set -euo pipefail

repository_root="${CAPELL_CHECKOUT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
consumer_root="${CAPELL_ADMIN_ONLY_CONSUMER_ROOT:-}"
remove_consumer=false
admin_email="admin@example.test"

if [[ -z "${consumer_root}" ]]; then
    consumer_root="$(mktemp -d "${TMPDIR:-/tmp}/capell-admin-only-consumer.XXXXXX")"
    remove_consumer=true
fi

cleanup() {
    if [[ "${remove_consumer}" == true ]]; then
        rm -rf "${consumer_root}"
    fi
}

trap cleanup EXIT

composer create-project --no-interaction --no-progress --prefer-dist laravel/laravel "${consumer_root}/host"
cd "${consumer_root}/host"

composer config minimum-stability dev
composer config prefer-stable true

# Only Core and Admin get path repositories. Frontend is left to resolve from
# nowhere, and the test below fails if Composer installs it anyway.
for package in core admin; do
    composer config "repositories.capell-${package}" --json \
        "{\"type\":\"path\",\"url\":\"${repository_root}/packages/${package}\",\"options\":{\"symlink\":false,\"versions\":{\"capell-app/${package}\":\"1.x-dev\"}}}"
done

composer require --no-interaction --no-progress --with-all-dependencies capell-app/core:@dev capell-app/admin:@dev
# --theme=none matters: the default theme requires Frontend, so without it the
# installer downloads Frontend even though only Admin was asked for.
php artisan capell:install --no-interaction --packages=capell-app/admin --theme=none \
    --url=http://admin-only.test --admin-email="${admin_email}"

cp "${repository_root}/scripts/admin-only-consumer/AdminWithoutFrontendTest.php.stub" \
    tests/Feature/AdminWithoutFrontendTest.php

# The host's phpunit.xml points at an empty in-memory database; use the installed one.
CAPELL_ADMIN_ONLY_EMAIL="${admin_email}" DB_DATABASE="${consumer_root}/host/database/database.sqlite" \
    php vendor/bin/phpunit --do-not-cache-result --configuration=phpunit.xml --fail-on-risky \
        tests/Feature/AdminWithoutFrontendTest.php

printf 'Admin-only consumer verified at %s\n' "${consumer_root}"
