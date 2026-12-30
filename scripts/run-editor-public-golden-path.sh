#!/usr/bin/env bash

set -euo pipefail

repository_root="${CAPELL_CHECKOUT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
packages_root="${CAPELL_PACKAGES_ROOT:-}"
consumer_root="${CAPELL_GOLDEN_PATH_CONSUMER_ROOT:-}"
artifact_dir="${CAPELL_GOLDEN_PATH_ARTIFACT_DIR:-${repository_root}/test-results/editor-public-golden-path}"
fixture_path="${repository_root}/tests/fixtures/editor-public-golden-path.json"
server_port="${CAPELL_GOLDEN_PATH_PORT:-8765}"
base_url="http://127.0.0.1:${server_port}"
remove_consumer=false
server_pid=""
server_log=""
diagnostic_secrets='[]'
laravel_skeleton_version="${CAPELL_GOLDEN_PATH_LARAVEL_VERSION:-13.0.0}"

# The same site and journey on another setup. Leave it empty for the usual one.
#   small-memory   PHP-FPM behind nginx with the memory limits the hosting guide names
#   redis          cache, sessions and queue on Redis, with a real queue worker
#   firefox|webkit the editor journey in that browser
#   accessibility  the axe rules on the main screens
variant="${CAPELL_GOLDEN_PATH_VARIANT:-}"
web_memory_limit="${CAPELL_GOLDEN_PATH_WEB_MEMORY_LIMIT:-128M}"
browser=chromium
install_php=(php)
helper_pids=()
journeys=(
    tests/Browser/editor-public-golden-path.spec.js
    tests/Browser/admin-phone-width.spec.js
    packages/admin/tests/Browser/rich-editor-stored-html.spec.js
    packages/admin/tests/Browser/changes-without-typing.spec.js
    packages/admin/tests/Browser/signed-out-form.spec.js
    packages/frontend/tests/Browser/default-demo-smoke.spec.js
)

case "${variant}" in
    '') ;;
    small-memory)
        # docs/operations/marketplace-hosting.md: installing needs 384 MB, everyday commands 256 MB without OPcache.
        # The everyday limit is the php.ini one, so the processes a command starts have it too.
        install_php=(php -d memory_limit=384M)
        if [[ "$(php -r 'echo ini_get("memory_limit");')" != 256M ]]; then
            echo "Set memory_limit=256M in the php.ini of the command line for the small-memory setup." >&2
            exit 2
        fi
        ;;
    redis)
        : "${REDIS_HOST:?Set REDIS_HOST to the Redis server}"
        : "${REDIS_PORT:?Set REDIS_PORT to the Redis port}"
        journeys=(tests/Browser/editor-public-golden-path.spec.js)
        ;;
    firefox | webkit)
        browser="${variant}"
        journeys=(tests/Browser/editor-public-golden-path.spec.js)
        ;;
    accessibility)
        journeys=(tests/Browser/accessibility.spec.js)
        ;;
    *)
        echo "Unknown CAPELL_GOLDEN_PATH_VARIANT: ${variant}" >&2
        exit 2
        ;;
esac

if [[ ! -f "${packages_root}/packages/discovery-foundation/composer.json" || ! -f "${packages_root}/packages/html-cache/composer.json" || ! -f "${packages_root}/packages/layout-builder/composer.json" || ! -f "${packages_root}/packages/navigation/composer.json" ]]; then
    echo "CAPELL_PACKAGES_ROOT must point to a capell-packages checkout containing discovery-foundation, html-cache, layout-builder and navigation." >&2
    exit 2
fi

if [[ ! -x "${repository_root}/node_modules/.bin/playwright" ]]; then
    echo "Playwright is not installed. Run npm ci in the Capell checkout first." >&2
    exit 2
fi

if [[ ! "${laravel_skeleton_version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "CAPELL_GOLDEN_PATH_LARAVEL_VERSION must be an exact semantic version." >&2
    exit 2
fi

if [[ "${CAPELL_GOLDEN_PATH_REQUIRE_CLEAN:-false}" == true ]] && [[ -n "$(git -C "${repository_root}" status --porcelain --untracked-files=no)" ]]; then
    echo "The exact-head journey requires a clean tracked Capell checkout." >&2
    exit 2
fi

if [[ -z "${consumer_root}" ]]; then
    consumer_root="$(mktemp -d "${TMPDIR:-/tmp}/capell-editor-public-golden-path.XXXXXX")"
    remove_consumer=true
fi

mkdir -p "${artifact_dir}"
artifact_dir="$(cd "${artifact_dir}" && pwd)"
server_log="${consumer_root}/capell-server.log"

fixture_value() {
    node -e 'const fixture = require(process.argv[1]); const value = process.argv[2].split(".").reduce((carry, key) => carry[key], fixture); process.stdout.write(String(value));' "${fixture_path}" "$1"
}

admin_name="$(fixture_value admin.name)"
admin_email="$(fixture_value admin.email)"
admin_password="$(fixture_value admin.password)"
diagnostic_secrets="$(node -e 'const fixture = require(process.argv[1]); process.stdout.write(JSON.stringify([fixture.admin.name, fixture.admin.email, fixture.admin.password]));' "${fixture_path}")"

write_failure_evidence() {
    local log_paths=("${server_log}")
    local log_path

    if [[ -d "${consumer_root}/storage/logs" ]]; then
        while IFS= read -r log_path; do
            log_paths+=("${log_path}")
        done < <(find "${consumer_root}/storage/logs" -maxdepth 1 -type f -name '*.log' -print | sort)
    fi

    CAPELL_DIAGNOSTIC_SECRETS="${diagnostic_secrets}" \
        node "${repository_root}/tests/Browser/support/redact-log.js" \
        "${artifact_dir}/backend-redacted.log" \
        "${log_paths[@]}"
}

cleanup() {
    local status=$?
    local helper_pid

    for helper_pid in ${helper_pids[@]+"${helper_pids[@]}"}; do
        kill "${helper_pid}" 2>/dev/null || true
        wait "${helper_pid}" 2>/dev/null || true
    done

    if [[ -n "${server_pid}" ]] && kill -0 "${server_pid}" 2>/dev/null; then
        kill "${server_pid}"
        if ! wait "${server_pid}" 2>/dev/null; then
            # SIGTERM is the expected shutdown path for the owned server.
            :
        fi
    fi

    if [[ "${status}" -ne 0 ]]; then
        write_failure_evidence
        echo "Golden-path failure evidence: ${artifact_dir}" >&2
    fi

    if [[ "${remove_consumer}" == true && "${CAPELL_GOLDEN_PATH_KEEP_CONSUMER:-false}" != true ]]; then
        case "${consumer_root}" in
            "${TMPDIR:-/tmp}"/capell-editor-public-golden-path.*)
                rm -rf "${consumer_root}"
                ;;
            *)
                echo "Refusing to remove unexpected consumer path: ${consumer_root}" >&2
                ;;
        esac
    fi
}

trap cleanup EXIT

root_sha="$(git -C "${repository_root}" rev-parse HEAD)"
packages_sha="${CAPELL_PACKAGES_HEAD:-}"
root_dirty=false

actual_packages_sha="$(git -C "${packages_root}" rev-parse HEAD)"

if [[ -n "${packages_sha}" && "${packages_sha}" != "${actual_packages_sha}" ]]; then
    echo "CAPELL_PACKAGES_HEAD must match the checked-out companion source." >&2
    exit 2
fi

packages_sha="${actual_packages_sha}"

if [[ ! "${packages_sha}" =~ ^[0-9a-f]{40}$ ]]; then
    echo "The companion package source revision must be a full Git SHA." >&2
    exit 2
fi

if [[ -n "$(git -C "${repository_root}" status --porcelain --untracked-files=no)" ]]; then
    root_dirty=true
fi

CAPELL_EVIDENCE_ROOT_SHA="${root_sha}" \
CAPELL_EVIDENCE_PACKAGES_SHA="${packages_sha}" \
CAPELL_EVIDENCE_ROOT_DIRTY="${root_dirty}" \
CAPELL_EVIDENCE_LARAVEL_SKELETON="${laravel_skeleton_version}" \
node -e '
const fs = require("node:fs");
const evidence = {
    capellHead: process.env.CAPELL_EVIDENCE_ROOT_SHA,
    capellPackagesHead: process.env.CAPELL_EVIDENCE_PACKAGES_SHA,
    capellTrackedCheckoutDirty: process.env.CAPELL_EVIDENCE_ROOT_DIRTY === "true",
    laravelSkeletonVersion: process.env.CAPELL_EVIDENCE_LARAVEL_SKELETON,
    generatedAt: new Date().toISOString(),
};
fs.writeFileSync(process.argv[1], `${JSON.stringify(evidence, null, 2)}\n`);
' "${artifact_dir}/source-revisions.json"

composer create-project \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    laravel/laravel \
    "${consumer_root}" \
    "${laravel_skeleton_version}"

cd "${consumer_root}"

composer config minimum-stability dev
composer config prefer-stable true

path_repository_json() {
    node -e '
const packageName = process.argv[1];
const packagePath = process.argv[2];
process.stdout.write(JSON.stringify({
    type: "path",
    url: packagePath,
    options: {
        symlink: true,
        versions: { [packageName]: "1.x-dev" },
    },
}));
' "$1" "$2"
}

# Pull-request merge refs are detached. Explicit branch-alias versions make the
# fresh consumer solve the eight version-aligned split packages from the checked
# out monorepo head. This matches the public release topology and preserves the
# vendor/capell-app/<package> paths used by install-time asset integration.
for foundation_package in core admin frontend marketplace; do
    composer config "repositories.capell-${foundation_package}" --json \
        "$(path_repository_json "capell-app/${foundation_package}" "${repository_root}/packages/${foundation_package}")"
done

composer config repositories.capell-discovery-foundation --json \
    "$(path_repository_json capell-app/discovery-foundation "${packages_root}/packages/discovery-foundation")"
composer config repositories.capell-html-cache --json \
    "$(path_repository_json capell-app/html-cache "${packages_root}/packages/html-cache")"
composer config repositories.capell-layout-builder --json \
    "$(path_repository_json capell-app/layout-builder "${packages_root}/packages/layout-builder")"
composer config repositories.capell-navigation --json \
    "$(path_repository_json capell-app/navigation "${packages_root}/packages/navigation")"
composer require \
    --no-interaction \
    --no-progress \
    --with-all-dependencies \
    capell-app/core:1.x-dev \
    capell-app/admin:1.x-dev \
    capell-app/frontend:1.x-dev \
    capell-app/marketplace:1.x-dev \
    capell-app/discovery-foundation:1.x-dev \
    capell-app/html-cache:1.x-dev \
    capell-app/layout-builder:1.x-dev \
    capell-app/navigation:1.x-dev

php artisan --version | tee "${artifact_dir}/consumer-framework-version.txt"

cp .env.example .env
touch database/database.sqlite

cat >> .env <<ENV

APP_ENV=testing
APP_DEBUG=false
APP_URL=${base_url}
ASSET_URL=${base_url}
DB_CONNECTION=sqlite
DB_DATABASE=${consumer_root}/database/database.sqlite
CACHE_STORE=file
SESSION_DRIVER=file
QUEUE_CONNECTION=sync
MAIL_MAILER=array
CAPELL_HTML_CACHE=true
CAPELL_WRITE_HTML_CACHE=true
CAPELL_HTML_CACHE_ORIGIN_SWR=false
CAPELL_HTML_CACHE_HIT_RECORDING=false
CAPELL_HTML_CACHE_INVALIDATION_MODE=instant
ENV

if [[ "${variant}" == redis ]]; then
    sed -i.bak -E '/^(CACHE_STORE|SESSION_DRIVER|QUEUE_CONNECTION|REDIS_[A-Z]+)=/d' .env
    cat >> .env <<ENV
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis
REDIS_HOST=${REDIS_HOST}
REDIS_PORT=${REDIS_PORT}
ENV
fi

php artisan key:generate --force --ansi
php artisan package:discover --ansi
php artisan migrate --force --ansi
"${install_php[@]}" artisan capell:install \
    --no-interaction \
    --url="${base_url}" \
    --packages=all \
    --theme=default \
    --admin-email="${admin_email}"
# capell:install gives the account a generated password. The browser test signs in through the
# login form, so set the fixture's name and password here. Both pass through the environment,
# never the command line.
# shellcheck disable=SC2016 # PHP code, expanded by PHP
GOLDEN_PATH_ADMIN_EMAIL="${admin_email}" \
GOLDEN_PATH_ADMIN_NAME="${admin_name}" \
GOLDEN_PATH_ADMIN_PASSWORD="${admin_password}" \
    php artisan tinker --execute='$model = config("auth.providers.users.model"); $user = $model::query()->where("email", getenv("GOLDEN_PATH_ADMIN_EMAIL"))->firstOrFail(); $user->forceFill(["name" => getenv("GOLDEN_PATH_ADMIN_NAME"), "password" => Illuminate\Support\Facades\Hash::make(getenv("GOLDEN_PATH_ADMIN_PASSWORD"))])->save();'
php artisan migrate --force --ansi
php artisan filament:assets --ansi

npm install --ignore-scripts --no-audit --no-fund

if grep --quiet 'fonts:' vite.config.js; then
    php -r '
$path = "vite.config.js";
$contents = file_get_contents($path);
$updated = preg_replace(
    "/\n\s*fonts:\s*\[\n.*?\n\s*\],/s",
    "\n            fonts: [],",
    (string) $contents,
    1,
    $replacements,
);

if ($updated === null || $replacements !== 1) {
    throw new RuntimeException("Unable to disable the consumer remote font.");
}

file_put_contents($path, $updated);
'
fi

npm run build
php artisan optimize:clear --ansi

start_built_in_server() {
    (
        cd "${consumer_root}/public"
        exec php -S "127.0.0.1:${server_port}" \
            "${consumer_root}/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
    ) > "${server_log}" 2>&1 &
    server_pid=$!
}

# php_admin_value: nothing in the application can raise the limit for itself. One worker, as the
# built-in server has, so SQLite never sees two writers.
start_small_memory_server() {
    local fpm_binary probe

    fpm_binary="$(command -v php-fpm8.4 || command -v php-fpm)"
    mkdir -p "${consumer_root}/server"
    cat > "${consumer_root}/server/fpm.conf" <<FPM
[global]
daemonize = no
error_log = ${consumer_root}/server/fpm.log
[www]
listen = ${consumer_root}/server/fpm.sock
pm = static
pm.max_children = 1
catch_workers_output = yes
access.log = ${consumer_root}/server/memory.log
access.format = "%{mega}M MB %s %m %r"
php_admin_value[memory_limit] = ${web_memory_limit}
FPM
    cat > "${consumer_root}/server/nginx.conf" <<NGINX
daemon off;
pid ${consumer_root}/server/nginx.pid;
error_log ${consumer_root}/server/nginx.log;
events {}
http {
    include /etc/nginx/mime.types;
    access_log off;
    client_max_body_size 64m;
    client_body_temp_path ${consumer_root}/server/body;
    fastcgi_temp_path ${consumer_root}/server/fastcgi;
    proxy_temp_path ${consumer_root}/server/proxy;
    scgi_temp_path ${consumer_root}/server/scgi;
    uwsgi_temp_path ${consumer_root}/server/uwsgi;
    server {
        listen 127.0.0.1:${server_port};
        root ${consumer_root}/public;
        location / {
            try_files \$uri /index.php?\$query_string;
        }
        location ~ ^/(index|limits)\.php\$ {
            include /etc/nginx/fastcgi_params;
            fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
            fastcgi_pass unix:${consumer_root}/server/fpm.sock;
            fastcgi_buffer_size 32k;
            fastcgi_buffers 16 32k;
            fastcgi_read_timeout 120;
        }
    }
}
NGINX
    "${fpm_binary}" -d opcache.enable=1 -y "${consumer_root}/server/fpm.conf" > "${server_log}" 2>&1 &
    helper_pids+=("$!")
    nginx -e "${consumer_root}/server/nginx.log" -c "${consumer_root}/server/nginx.conf" >> "${server_log}" 2>&1 &
    server_pid=$!

    # The limit counts only when the server really runs with it.
    echo '<?php echo ini_get("memory_limit"), " ", (opcache_get_status(false)["opcache_enabled"] ?? false) ? "opcache" : "no opcache";' > "${consumer_root}/public/limits.php"
    probe="$(curl --retry 20 --retry-delay 1 --retry-all-errors --silent --show-error "${base_url}/limits.php")"
    rm "${consumer_root}/public/limits.php"
    if [[ "${probe}" != "${web_memory_limit} opcache" ]]; then
        echo "The web server runs with [${probe}], not with ${web_memory_limit} and OPcache." >&2
        exit 1
    fi
}

start_queue_worker() {
    php -d memory_limit=640M artisan queue:work redis --queue=default,cdn,capell-marketplace --memory=512 --tries=1 --sleep=1 \
        > "${consumer_root}/storage/logs/queue-worker.log" 2>&1 &
    helper_pids+=("$!")
    # The journey runs this before it reads the page as a visitor: it waits for the worker, never does its work.
    cat > "${consumer_root}/wait-for-queue.php" <<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$waiting = static fn (): int => array_sum(array_map(
    static fn (string $queue): int => Illuminate\Support\Facades\Queue::connection('redis')->size($queue),
    ['default', 'cdn', 'capell-marketplace'],
));
for ($tries = 0; $tries < 240 && $waiting() > 0; $tries++) {
    usleep(250_000);
}
if ($waiting() > 0) {
    throw new RuntimeException($waiting() . ' job(s) are still waiting on Redis after a minute.');
}
PHP
    export CAPELL_GOLDEN_PATH_WAIT_FOR_QUEUE="${consumer_root}/wait-for-queue.php"
}

# Says what the setup really used. A journey can pass while the setup under test was never in use.
check_small_memory() {
    local out_of_memory summary

    summary="$(sort -rn "${consumer_root}/server/memory.log" | awk '!seen[$0]++' | head -8)"
    printf 'Most memory one request took, with a limit of %s:\n%s\n' "${web_memory_limit}" "${summary}"
    out_of_memory="$(grep -rhoE 'Allowed memory size of [0-9]+ bytes exhausted[^{]*' "${consumer_root}/server/fpm.log" "${consumer_root}/storage/logs" | sort | uniq -c || true)"
    if [[ -n "${out_of_memory}" ]]; then
        printf 'PHP ran out of memory:\n%s\n' "${out_of_memory}" >&2
        return 1
    fi
}

check_redis() {
    local worker_log="${consumer_root}/storage/logs/queue-worker.log"

    printf 'Jobs the worker did:\n'
    # "2026-01-31 12:00:00 App\Jobs\Name ..... 10ms DONE"; a long name leaves no room for the dots.
    grep -aE ' (DONE|FAIL)$' "${worker_log}" | sed -E 's/^ *[0-9-]+ [0-9:]+ +//; s/ *\.* +[^ ]+ (DONE|FAIL)$/ \1/' | sort | uniq -c || true
    if ! grep -q ' DONE$' "${worker_log}" || grep -q ' FAIL$' "${worker_log}"; then
        echo "The queue worker did no job, or a job failed." >&2
        return 1
    fi
    php artisan tinker --execute='
        $store = Illuminate\Support\Facades\Cache::getStore();
        $keys = Illuminate\Support\Facades\Redis::connection("cache")->command("dbsize");
        $session = config("session.driver");
        echo "cache: ".get_class($store).", keys on Redis: {$keys}, sessions: {$session}, session files: ".count(glob(storage_path("framework/sessions/*"))).PHP_EOL;
        if (! $store instanceof Illuminate\Cache\RedisStore || $keys < 1 || $session !== "redis" || glob(storage_path("framework/sessions/*")) !== []) { throw new RuntimeException("The site did not keep its cache and sessions on Redis."); }
    '
}

case "${variant}" in
    small-memory) start_small_memory_server ;;
    redis)
        start_queue_worker
        start_built_in_server
        ;;
    *) start_built_in_server ;;
esac

server_ready=false
for attempt in {1..30}; do
    if curl --max-time 30 --fail --silent --show-error "${base_url}/admin/login" >/dev/null; then
        server_ready=true
        break
    fi

    sleep 1
done

if [[ "${server_ready}" != true ]]; then
    echo "The fresh consumer did not become ready at ${base_url}." >&2
    exit 1
fi

# One after the other: the server answers one request at a time. Every journey runs, so one that
# fails does not hide what the next would have found.
failed_journeys=()
for spec in "${journeys[@]}"; do
    journey="$(basename "${spec}" .spec.js)"
    only=()
    if [[ "${journey}" == default-demo-smoke ]]; then
        # Its administration test expects the demo's SEO fields; the editor journey covers that part here.
        only=(--grep 'public homepage')
    fi
    if CAPELL_GOLDEN_PATH_URL="${base_url}" \
        CAPELL_GOLDEN_PATH_ARTIFACT_DIR="${artifact_dir}" \
        CAPELL_GOLDEN_PATH_BROWSER="${browser}" \
        CAPELL_SMOKE_URL="${base_url}" \
        CAPELL_SMOKE_ADMIN_EMAIL="${admin_email}" \
        CAPELL_SMOKE_ADMIN_PASSWORD="${admin_password}" \
        CAPELL_CONSUMER_VENDOR="${consumer_root}/vendor" \
        "${repository_root}/node_modules/.bin/playwright" test \
        "${repository_root}/${spec}" \
        ${only[@]+"${only[@]}"} \
        --config="${repository_root}/playwright.config.js" \
        --project="${browser}" \
        --output="${consumer_root}/playwright-output/${journey}" \
        --reporter=line; then
        echo "Journey passed: ${journey}"
    else
        echo "Journey failed: ${journey}" >&2
        failed_journeys+=("${journey}")
    fi
done

setup_ok=true
case "${variant}" in
    small-memory) check_small_memory || setup_ok=false ;;
    redis) check_redis || setup_ok=false ;;
esac

if [[ "${#failed_journeys[@]}" -gt 0 || "${setup_ok}" != true ]]; then
    exit 1
fi
