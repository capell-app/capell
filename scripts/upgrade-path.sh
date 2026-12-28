#!/usr/bin/env bash
# shellcheck disable=SC2016 # the single-quoted blocks are PHP programs, not shell text
# Prove a site on the last published Capell release upgrades cleanly to this Core.
#
# Usage:
#   scripts/upgrade-path.sh [options]
#
# Options:
#   --core-path DIR     Checked-out Core monorepo to upgrade to (default: this repository).
#   --from VERSION      Published release to start from, for example 1.0.79
#                       (default: the newest stable capell-app/core on Packagist).
#   --skeleton NAME     Skeleton package for create-project (default: capell-app/capell-skeleton).
#   --database ENGINE   sqlite (default, the skeleton's own) or mariadb, the engine production
#                       runs. mariadb starts a disposable mariadb:11.8 container with Docker,
#                       published on 127.0.0.1 only, and removes it afterwards.
#   --driver NAME       Laravel driver the app reaches MariaDB through: mysql (default, as
#                       production does) or mariadb, which creates uuid columns as MariaDB's
#                       native UUID type. Only with --database mariadb.
#   --port PORT         Port for `php artisan serve` on 127.0.0.1 (default: 8010).
#   --workdir DIR       Scratch directory for the app, evidence and logs (default: a new temp
#                       directory, removed after a passing run and kept after a failing one).
#   --summary FILE      Append the markdown result table here
#                       (default: $GITHUB_STEP_SUMMARY when set, otherwise only printed).
#   --inject FAULT      Seed a fault before the upgrade; the run must then fail.
#                       broken-step: an upgrade step that throws.
#                       destructive-migration: a migration that drops a populated column.
#   --no-self-check     Skip the two closing steps that seed those faults into the upgraded
#                       site to prove the check still detects them.
#   --keep              Keep the generated app after the run.
#   -h, --help          Show this help.
#
# What it does: creates a skeleton app pinned to the published release, installs Capell with
# demo content, records every table, every public page and every admin page, switches Composer
# to the Core packages in --core-path with the Composer commands printed in the upgrade guide
# (docs/operations/upgrading.md, Standard flow), then follows its order (capell:upgrade,
# capell:frontend-after-install, capell:runtime-refresh). It passes only when the upgrade and
# every upgrade step succeed, a second upgrade has nothing left to do, no table, column, row or
# value has gone, every public page that rendered still renders with the title it had, every
# admin page that rendered still renders for the administrator created before the upgrade, no
# page has become a server error, and nothing was logged as an error.
#
# The check compares the upgraded site with the published one, so a fault the published release
# already has is not blamed on the upgrade: a page that was a 404 may stay one, and a sign-in
# that already failed is reported as a warning in the summary.
#
# Companion packages come from Packagist at their newest release on both sides of the upgrade,
# so this measures a Core change against what a site owner has installed today; a --from older
# than those packages accept will not resolve. An intended removal of data is declared, with
# its reason, in
# scripts/upgrade-path/allowed-changes.json.
#
# Exit codes: 0 the site upgraded cleanly, 1 a step failed, 2 usage error,
# 3 a required tool is missing.
#
# Local run:  heavy run -w 2 upgrade-path -- scripts/upgrade-path.sh
#             heavy run -w 2 upgrade-path -- scripts/upgrade-path.sh --database mariadb
#             heavy run -w 2 upgrade-path -- scripts/upgrade-path.sh --database mariadb --driver mariadb
# Test:       bash tests/Shell/upgrade-path.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HELPERS="$SCRIPT_DIR/upgrade-path"

CORE_PATH="$(cd "$SCRIPT_DIR/.." && pwd)"
FROM=""
SKELETON="capell-app/capell-skeleton"
DATABASE="sqlite"
DRIVER=""
MARIADB_IMAGE="mariadb:11.8"
PORT=8010
WORKDIR=""
SUMMARY="${GITHUB_STEP_SUMMARY:-}"
INJECT=""
SELF_CHECK=1
KEEP=0
# Higher than any released 1.x, so every ^1.0 constraint in the Packagist packages accepts it.
PATH_VERSION="1.999.0"
ADMIN_EMAIL="upgrade-path@example.test"
ERROR_LEVELS='\.(ERROR|CRITICAL|ALERT|EMERGENCY):'

STEPS=()
AUTO_WORKDIR=0
APP_DIR=""
LOG_DIR=""
EVIDENCE_DIR=""
ROWS=()
TOTAL_MS=0
FAILED_STEP=""

usage_error() {
    printf 'upgrade-path: %s\n' "$1" >&2
    printf 'Run with --help for usage.\n' >&2
    exit 2
}

print_help() {
    sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

parse_args() {
    while (($# > 0)); do
        case "$1" in
            -h | --help)
                print_help
                exit 0
                ;;
            --keep)
                KEEP=1
                shift
                ;;
            --no-self-check)
                SELF_CHECK=0
                shift
                ;;
            --core-path | --from | --skeleton | --database | --driver | --port | --workdir | --summary | --inject)
                (($# >= 2)) || usage_error "$1 needs a value"
                case "$1" in
                    --core-path) CORE_PATH="$2" ;;
                    --from) FROM="${2#v}" ;;
                    --skeleton) SKELETON="$2" ;;
                    --database) DATABASE="$2" ;;
                    --driver) DRIVER="$2" ;;
                    --port) PORT="$2" ;;
                    --workdir) WORKDIR="$2" ;;
                    --summary) SUMMARY="$2" ;;
                    --inject) INJECT="$2" ;;
                esac
                shift 2
                ;;
            *)
                usage_error "unknown option: $1"
                ;;
        esac
    done

    [[ "$PORT" =~ ^[0-9]+$ && "$PORT" -ge 1 && "$PORT" -le 65535 ]] || usage_error "--port must be between 1 and 65535"
    [[ -d "$CORE_PATH/packages/core" ]] || usage_error "--core-path $CORE_PATH has no packages/core directory"
    [[ -z "$FROM" || "$FROM" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || usage_error "--from must be a released version such as 1.0.79"
    [[ "$DATABASE" == "sqlite" || "$DATABASE" == "mariadb" ]] || usage_error "--database must be sqlite or mariadb"
    [[ -z "$DRIVER" || "$DATABASE" == "mariadb" ]] || usage_error "--driver only applies with --database mariadb"
    [[ -z "$DRIVER" || "$DRIVER" == "mysql" || "$DRIVER" == "mariadb" ]] || usage_error "--driver must be mysql or mariadb"
    [[ "$DATABASE" != "mariadb" || -n "$DRIVER" ]] || DRIVER="mysql"
    [[ -z "$INJECT" || "$INJECT" == "broken-step" || "$INJECT" == "destructive-migration" ]] ||
        usage_error "--inject must be broken-step or destructive-migration"

    build_steps
}

build_steps() {
    STEPS=()
    if [[ "$DATABASE" == "mariadb" ]]; then
        STEPS+=("Start a MariaDB 11.8 server|step_start_database")
    fi
    STEPS+=(
        "Create an app on the published release|step_create_published_app"
        "Install Capell with demo content|step_install_demo_site"
        "Record the site before the upgrade|step_record_before"
        "Update Composer to the Core under test|step_update_composer"
        "Run capell:upgrade|step_run_upgrade"
        "A second upgrade has nothing left to do|step_upgrade_is_settled"
        "Site data survived|step_data_survived"
        "Rebuild assets and runtime caches|step_refresh_runtime"
        "Public pages render as before|step_public_pages_render"
        "Stored pages are stored again|step_stored_again"
        "Admin pages render as before|step_admin_pages_render"
        "Nothing was logged as an error|step_no_errors_logged"
        "The administrator signs in as before|step_sign_in_as_before"
        "A User model from an earlier starter kit still works|step_earlier_user_model"
    )

    # A seeded fault already ends the run red, so the closing proofs would never be reached.
    if ((SELF_CHECK == 1)) && [[ -z "$INJECT" ]]; then
        STEPS+=(
            "Proof: a broken upgrade step fails the upgrade|step_proof_broken_step"
            "Proof: a destructive migration is reported|step_proof_destructive_migration"
        )
    fi
}

now_ms() {
    perl -MTime::HiRes=time -e 'printf "%d", time() * 1000'
}

format_seconds() {
    awk -v ms="$1" 'BEGIN { printf "%.1f s", ms / 1000 }'
}

require_tools() {
    local tool
    local tools=(php composer curl perl awk openssl npm)
    [[ "$DATABASE" != "mariadb" ]] || tools+=(docker)
    for tool in "${tools[@]}"; do
        command -v "$tool" >/dev/null 2>&1 || {
            printf 'upgrade-path: %s is required but not installed\n' "$tool" >&2
            exit 3
        }
    done
}

# The newest stable version in `composer show --all --format=json` output on stdin; prints
# nothing when there is none.
latest_stable_version() {
    php -r '
        $versions = json_decode(stream_get_contents(STDIN), true)["versions"] ?? [];
        $stable = [];
        foreach ($versions as $version) {
            if (preg_match("/^v?(\d+\.\d+\.\d+)$/", (string) $version, $match) === 1) {
                $stable[] = $match[1];
            }
        }
        usort($stable, "version_compare");
        echo implode("", array_slice($stable, -1)), PHP_EOL;
    '
}

resolve_from_version() {
    [[ -n "$FROM" ]] && return 0
    FROM="$(composer show --all --format=json --no-interaction capell-app/core 2>/dev/null | latest_stable_version)" || true
    [[ -n "$FROM" ]] || {
        echo "could not read the newest capell-app/core release from Packagist; pass --from"
        return 1
    }
}

# Every Node process this run starts (npm, vite) answers web-font requests from
# offline-fonts.mjs instead of the network: the skeleton's build downloads a font, and a slow
# font host is not a fault in the change under test. Quoted so a path with spaces still loads.
use_offline_fonts() {
    # shellcheck disable=SC2089,SC2090 # the quotes are for Node's NODE_OPTIONS parser, not the shell
    export NODE_OPTIONS="${NODE_OPTIONS:+$NODE_OPTIONS }--import \"$SCRIPT_DIR/offline-fonts.mjs\""
}

prepare_workdir() {
    if [[ -z "$WORKDIR" ]]; then
        WORKDIR="$(mktemp -d "${TMPDIR:-/tmp}/upgrade-path.XXXXXX")"
        AUTO_WORKDIR=1
    else
        mkdir -p "$WORKDIR"
    fi
    WORKDIR="$(cd "$WORKDIR" && pwd)"
    [[ ! -e "$WORKDIR/app" ]] || usage_error "--workdir $WORKDIR already holds an app from an earlier run"
    APP_DIR="$WORKDIR/app"
    LOG_DIR="$WORKDIR/logs"
    EVIDENCE_DIR="$WORKDIR/evidence"
    mkdir -p "$LOG_DIR" "$EVIDENCE_DIR"
}

# Steps run in subshells, so the server's process id is kept in a file.
stop_server() {
    local pid_file="$WORKDIR/server.pid" pid
    [[ -n "$WORKDIR" && -f "$pid_file" ]] || return 0
    pid="$(cat "$pid_file")"
    rm -f "$pid_file"
    kill_tree "$pid"
}

# Stops a process and everything it started: the server is a shell that runs `php artisan
# serve`, which starts the PHP server itself. Children are found by parent id, never by name.
kill_tree() { # pid
    local child
    for child in $(pgrep -P "$1" 2>/dev/null || true); do
        kill_tree "$child"
    done
    kill "$1" 2>/dev/null || true
}

# Said when a page request got no answer at all: whether the server is still there, how it ended
# and what it logged last, so a dead server is not read as 20 broken pages.
explain_server() {
    local pid_file="$WORKDIR/server.pid" exit_file="$WORKDIR/server.exit"
    echo "== the server stopped answering =="
    if [[ -f "$exit_file" ]]; then
        echo "php artisan serve exited with status $(cat "$exit_file") (137 = killed, 139 = crashed)"
    elif [[ -f "$pid_file" ]] && kill -0 "$(cat "$pid_file")" 2>/dev/null; then
        echo "php artisan serve is still running but does not answer"
    else
        echo "php artisan serve is no longer running"
    fi
    echo "-- the last lines of $LOG_DIR/serve.log --"
    tail -n 15 "$LOG_DIR/serve.log" 2>/dev/null || true
    echo "-- the host --"
    { free -m || vm_stat; } 2>/dev/null | head -n 4 || true
    { grep -m1 'model name' /proc/cpuinfo; nproc; php -v | head -n 1; } 2>/dev/null || true
    # Runners allow sudo without a password; a local machine that does not simply prints nothing.
    { sudo -n dmesg 2>/dev/null || dmesg 2>/dev/null; } | tail -n 8 || true
}

start_server() {
    local attempt pid
    stop_server
    if curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/"; then
        echo "port $PORT is already serving something else"
        return 1
    fi
    rm -f "$WORKDIR/server.exit"
    # The subshell stays as the server's parent so how the server ended is written down.
    (
        cd "$APP_DIR" || exit 1
        status=0
        php artisan serve --no-reload --host=127.0.0.1 --port="$PORT" >>"$LOG_DIR/serve.log" 2>&1 || status=$?
        echo "$status" >"$WORKDIR/server.exit"
    ) &
    pid=$!
    echo "$pid" >"$WORKDIR/server.pid"
    for attempt in $(seq 1 60); do
        [[ ! -f "$WORKDIR/server.exit" ]] || {
            echo "php artisan serve exited; see $LOG_DIR/serve.log"
            return 1
        }
        if curl -s -o /dev/null --max-time 5 "http://127.0.0.1:$PORT/"; then
            return 0
        fi
        sleep 0.5
    done
    echo "the server did not answer within 30 s (attempt $attempt)"
    return 1
}

# Removes only the container this run started, by the exact name it recorded.
stop_database() {
    local name_file="$WORKDIR/database-container"
    [[ -n "$WORKDIR" && -f "$name_file" ]] || return 0
    docker rm --force --volumes "$(cat "$name_file")" >/dev/null 2>&1 || true
    rm -f "$name_file"
}

# The site's database as a PDO data source name. Steps run in subshells, so a server's address
# and credentials are kept in files under the work directory.
database_dsn() {
    if [[ "$DATABASE" == "sqlite" ]]; then
        printf 'sqlite:%s\n' "$APP_DIR/database/database.sqlite"
    else
        cat "$WORKDIR/database-dsn"
    fi
}

database_tool() {
    (
        if [[ "$DATABASE" != "sqlite" ]]; then
            UPGRADE_PATH_DB_USER="root"
            UPGRADE_PATH_DB_PASSWORD="$(cat "$WORKDIR/database-password")"
            export UPGRADE_PATH_DB_USER UPGRADE_PATH_DB_PASSWORD
        fi
        php "$HELPERS/database.php" "$@"
    )
}

# Records the database and which pages have a stored copy, as evidence named after the moment.
snapshot_site() { # before, after, finished or after-fault
    php "$HELPERS/stored-pages.php" "$APP_DIR" "$EVIDENCE_DIR/stored-pages-$1.json" "$EVIDENCE_DIR/stored-files.json"
    database_tool snapshot "$(database_dsn)" "$EVIDENCE_DIR/database-$1.json" "$HELPERS/allowed-changes.json" "$EVIDENCE_DIR/stored-pages-$1.json"
}

cleanup() {
    stop_server
    stop_database
    if [[ "$KEEP" -eq 0 && -n "$APP_DIR" && -d "$APP_DIR" ]]; then
        rm -rf "$APP_DIR"
    fi
    if [[ "$AUTO_WORKDIR" -eq 1 && "$KEEP" -eq 0 && -z "$FAILED_STEP" && -n "$WORKDIR" ]]; then
        rm -rf "$WORKDIR"
    fi
}

foundation_packages() {
    local package
    for package in "$CORE_PATH"/packages/*/; do
        php -r 'echo json_decode(file_get_contents($argv[1]), true)["name"] ?? "", PHP_EOL;' "${package}composer.json"
    done
}

path_repository_json() {
    local versions="" name
    while IFS= read -r name; do
        [[ -n "$name" ]] || continue
        versions="${versions:+$versions,}\"$name\":\"$PATH_VERSION\""
    done < <(foundation_packages)
    printf '{"type":"path","url":"%s/packages/*","options":{"symlink":false,"versions":{%s}}}' "$CORE_PATH" "$versions"
}

installed_core_version() {
    (cd "$APP_DIR" && composer show --format=json --no-interaction capell-app/core) |
        php -r 'echo ltrim((string) (json_decode(stream_get_contents(STDIN), true)["versions"][0] ?? ""), "v"), PHP_EOL;'
}

artisan() {
    (cd "$APP_DIR" && php artisan "$@")
}

# The admin panel's path, read from its sign-in route so a renamed panel path is followed.
admin_path() {
    local path
    path="$(artisan route:list --json | php -r '
        foreach (json_decode(stream_get_contents(STDIN), true) as $route) {
            if (preg_match("/^filament\.[^.]+\.auth\.login$/", (string) ($route["name"] ?? "")) === 1) {
                echo "/", trim(dirname((string) $route["uri"]), "/"), PHP_EOL;
                break;
            }
        }
    ')"
    [[ -n "$path" ]] || {
        echo "no admin sign-in route is registered" >&2
        return 1
    }
    printf '%s\n' "$path"
}

# Every admin page that needs no record id: resource lists, create forms, dashboards, settings.
admin_page_uris() {
    artisan route:list --json | php -r '
        foreach (json_decode(stream_get_contents(STDIN), true) as $route) {
            $name = (string) ($route["name"] ?? "");
            $uri = (string) $route["uri"];
            if (str_starts_with($name, "filament.") && str_contains((string) $route["method"], "GET")
                && ! str_contains($uri, "{") && ! str_contains($name, ".auth.")) {
                echo $uri, PHP_EOL;
            }
        }
    ' | sort -u
}

error_log_lines() {
    local log
    for log in "$APP_DIR"/storage/logs/*.log; do
        [[ -f "$log" ]] || continue
        grep -E "$ERROR_LEVELS" "$log" || true
    done
}

seed_broken_step() {
    local providers="$APP_DIR/bootstrap/providers.php"
    cp "$HELPERS/fixtures/UpgradePathBrokenStepServiceProvider.php" "$APP_DIR/app/Providers/"
    cp "$providers" "$WORKDIR/providers.php.before-fault"
    php -r '
        $providers = require $argv[1];
        $providers[] = "App\\Providers\\UpgradePathBrokenStepServiceProvider";
        file_put_contents($argv[1], "<?php\n\nreturn " . var_export($providers, true) . ";\n");
    ' "$providers"
    # Capell's runtime cache lists the application's providers; a deploy rebuilds it.
    artisan capell:package-cache >>"$LOG_DIR/seeded-step.log" 2>&1
}

remove_broken_step() {
    cp "$WORKDIR/providers.php.before-fault" "$APP_DIR/bootstrap/providers.php"
    # Rebuild the runtime cache while the class still exists: the cache names it, and the
    # application cannot boot to rebuild a cache that names a missing provider.
    artisan capell:package-cache >>"$LOG_DIR/seeded-step.log" 2>&1
    rm -f "$APP_DIR/app/Providers/UpgradePathBrokenStepServiceProvider.php"
}

# Drops a populated column chosen from the pre-upgrade snapshot, as a careless migration would.
run_destructive_migration() {
    local table column migration="database/migrations/2099_01_01_000000_upgrade_path_drop_populated_column.php"
    read -r table column < <(database_tool pick-column "$EVIDENCE_DIR/database-before.json" "$HELPERS/allowed-changes.json")
    echo "seeded destructive migration drops $table.$column"
    cp "$HELPERS/fixtures/drop_populated_column.php" "$APP_DIR/$migration"
    UPGRADE_PATH_DROP_TABLE="$table" UPGRADE_PATH_DROP_COLUMN="$column" \
        artisan migrate --force --path="$migration" >>"$LOG_DIR/seeded-migration.log" 2>&1
}

step_start_database() {
    local name="upgrade-path-$$-$RANDOM" port attempt
    (umask 077 && openssl rand -hex 16 >"$WORKDIR/database-password")
    echo "$name" >"$WORKDIR/database-container"
    # The password reaches the container through the environment, never the command line.
    MARIADB_ROOT_PASSWORD="$(cat "$WORKDIR/database-password")" docker run --detach --name "$name" \
        --env MARIADB_ROOT_PASSWORD --env MARIADB_DATABASE=capell \
        --tmpfs /var/lib/mysql --publish 127.0.0.1::3306 "$MARIADB_IMAGE" >"$LOG_DIR/database.log" 2>&1
    port="$(docker port "$name" 3306/tcp | head -n 1 | sed 's/.*://')"
    [[ "$port" =~ ^[0-9]+$ ]]
    echo "$port" >"$WORKDIR/database-port"
    echo "mysql:host=127.0.0.1;port=$port;dbname=capell" >"$WORKDIR/database-dsn"
    for attempt in $(seq 1 90); do
        if database_tool ready "$(database_dsn)"; then
            echo "$MARIADB_IMAGE is accepting connections on 127.0.0.1:$port"
            return 0
        fi
        sleep 1
    done
    docker logs "$name" >>"$LOG_DIR/database.log" 2>&1
    echo "MariaDB did not accept connections within 90 s (attempt $attempt)"
    return 1
}

# Points the app's .env at the server this run started; SQLite keeps the skeleton's default.
# Production reaches MariaDB through Laravel's mysql driver, so that is the default.
configure_database() {
    [[ "$DATABASE" == "mariadb" ]] || return 0
    grep -vE '^#? ?DB_' "$APP_DIR/.env" >"$APP_DIR/.env.upgrade-path"
    {
        printf 'DB_CONNECTION=%s\nDB_HOST=127.0.0.1\nDB_PORT=%s\n' "$DRIVER" "$(cat "$WORKDIR/database-port")"
        printf 'DB_DATABASE=capell\nDB_USERNAME=root\nDB_PASSWORD=%s\n' "$(cat "$WORKDIR/database-password")"
    } >>"$APP_DIR/.env.upgrade-path"
    mv "$APP_DIR/.env.upgrade-path" "$APP_DIR/.env"
}

step_create_published_app() {
    local name
    resolve_from_version
    echo "upgrading from capell-app/core $FROM"
    echo "$FROM" >"$EVIDENCE_DIR/from-version"
    # The newest released skeleton, which the published release was tagged with, so the site starts
    # as `composer create-project` made it. The development branch can already be ahead of the
    # published release: once it dropped the retired installer, the published release no longer
    # installed from it.
    composer create-project "$SKELETON" "$APP_DIR" \
        --no-install --no-scripts --no-interaction --no-progress >"$LOG_DIR/create-project.log" 2>&1
    cd "$APP_DIR"
    while IFS= read -r name; do
        [[ -n "$name" ]] || continue
        composer require --no-update --no-interaction "$name:$FROM" >>"$LOG_DIR/composer-published.log" 2>&1
    done < <(foundation_packages)
    composer update --no-interaction --no-progress >>"$LOG_DIR/composer-published.log" 2>&1
    [[ -f .env ]] || cp .env.example .env
    configure_database
    composer run-script post-create-project-cmd --no-interaction >>"$LOG_DIR/composer-published.log" 2>&1
    [[ "$(installed_core_version)" == "$FROM" ]] || {
        echo "expected capell-app/core $FROM, Composer installed $(installed_core_version)"
        return 1
    }
}

step_install_demo_site() {
    # This installs the previous release, which may still take the older administrator options.
    # The check signs in through its own route, so the generated password is never needed.
    if [[ "$(artisan capell:install --help)" == *--admin-email* ]]; then
        artisan capell:install --no-interaction --demo \
            --site-name="Upgrade Path Check" \
            --url="http://127.0.0.1:$PORT" \
            --admin-email="$ADMIN_EMAIL" >"$LOG_DIR/install.log" 2>&1
        # A new site starts without the theme's sample pages, so add them: an upgrade that breaks
        # published pages shows only on a site that has some.
        artisan capell:theme-foundation-demo --no-interaction \
            --site="Upgrade Path Check" \
            --url="http://127.0.0.1:$PORT" >"$LOG_DIR/sample-pages.log" 2>&1
    else
        artisan capell:install --no-interaction --demo \
            --url="http://127.0.0.1:$PORT" \
            --name="Upgrade Path Check" \
            --email="$ADMIN_EMAIL" \
            --password="$(openssl rand -hex 16)" >"$LOG_DIR/install.log" 2>&1
    fi
    # The scratch app gains two routes that let the check act as this administrator; see the
    # fixture for why. They exist on both sides of the upgrade, so they cannot mask a change.
    cp "$HELPERS/fixtures/sign-in-route.php" "$APP_DIR/routes/upgrade-path-sign-in.php"
    printf "\nrequire __DIR__.'/upgrade-path-sign-in.php';\n" >>"$APP_DIR/routes/web.php"
    printf '%s' "$ADMIN_EMAIL" >"$APP_DIR/storage/app/upgrade-path-admin-email"
}

# Whether the administrator can sign in through the guard, as "200" or the failing status.
sign_in_status() {
    curl -s -o /dev/null -w '%{http_code}' --max-time 60 "http://127.0.0.1:$PORT/upgrade-path-check/sign-in"
}

warn() {
    printf 'WARNING: %s\n' "$1"
    printf '%s\n' "$1" >>"$EVIDENCE_DIR/warnings.txt"
}

# Runs the page checker. It exits 3 when a request got no answer; then the server is explained.
pages_tool() {
    local status=0
    php "$HELPERS/pages.php" "$@" || status=$?
    if ((status == 3)); then
        explain_server >&2
    fi
    return "$status"
}

# Starts an administrator session in a fresh cookie jar; the server must be running.
administrator_session() { # cookie jar
    rm -f "$1"
    [[ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 60 -c "$1" "http://127.0.0.1:$PORT/upgrade-path-check/session")" == "200" ]] || {
        echo "no session could be started for the administrator $ADMIN_EMAIL"
        return 1
    }
}

step_record_before() {
    local base="http://127.0.0.1:$PORT" jar="$WORKDIR/admin-cookies.txt" rendering
    database_tool page-paths "$(database_dsn)" >"$EVIDENCE_DIR/page-paths.txt"
    admin_page_uris >"$EVIDENCE_DIR/admin-paths-before.txt"
    start_server
    pages_tool crawl "$base" "$EVIDENCE_DIR/pages-before.json" "$(admin_path)" "$EVIDENCE_DIR/page-paths.txt" | tee "$LOG_DIR/pages-before.log"
    administrator_session "$jar"
    pages_tool record "$base" "$EVIDENCE_DIR/admin-before.json" "$EVIDENCE_DIR/admin-paths-before.txt" "$jar" >"$LOG_DIR/admin-before.log"
    tail -n 1 "$LOG_DIR/admin-before.log"
    sign_in_status >"$EVIDENCE_DIR/sign-in-before"
    stop_server
    echo "administrator sign-in on the published release: status $(cat "$EVIDENCE_DIR/sign-in-before")"
    # A site with no content or no working admin cannot show that an upgrade broke either.
    rendering="$(grep -c '^page ' "$LOG_DIR/pages-before.log" || true)"
    ((rendering >= 5)) || {
        echo "the demo install published only $rendering public page(s); the check needs content to protect"
        return 1
    }
    rendering="$(grep -c '^page ' "$LOG_DIR/admin-before.log" || true)"
    ((rendering >= 10)) || {
        echo "only $rendering admin page(s) render on the published release; the check needs an admin to protect"
        return 1
    }
    snapshot_site before
}

# The Composer commands of the upgrade guide's Standard flow, one per line, read from the guide so
# that a site owner's own commands are what this check runs.
guide_composer_commands() {
    local commands
    commands="$(awk '
        /^## /   { flow = ($0 == "## Standard flow") }
        /^```/   { code = ($0 == "```bash"); next }
        flow && code && /^composer / { print }
    ' "$CORE_PATH/docs/operations/upgrading.md")"
    [[ -n "$commands" ]] || {
        echo "the upgrade guide prints no Composer command under \"Standard flow\"" >&2
        return 1
    }
    printf '%s\n' "$commands"
}

step_update_composer() {
    local commands
    commands="$(guide_composer_commands)"
    cd "$APP_DIR"
    : >"$LOG_DIR/composer-upgrade.log"
    # Only for this check: the site was pinned to one release, and the newer Core is not on Packagist.
    composer config --json repositories.capell-core "$(path_repository_json)"
    # shellcheck disable=SC2046 # one argument per foundation package
    composer require --no-update --no-interaction $(foundation_packages | sed 's/$/:^1.0/') >>"$LOG_DIR/composer-upgrade.log" 2>&1
    echo "running the upgrade guide's commands:"
    printf '%s\n' "$commands"
    COMPOSER_NO_INTERACTION=1 bash -ec "$commands" >>"$LOG_DIR/composer-upgrade.log" 2>&1
    [[ "$(installed_core_version)" == "$PATH_VERSION" ]] || {
        echo "Composer did not install Core from $CORE_PATH (found $(installed_core_version))"
        return 1
    }
    # Errors from here on belong to the upgrade; keep what the published release logged apart.
    mkdir -p "$LOG_DIR/before-upgrade"
    find storage/logs -maxdepth 1 -name '*.log' -exec mv {} "$LOG_DIR/before-upgrade/" \;
    if [[ "$INJECT" == "broken-step" ]]; then
        seed_broken_step
        echo "seeded a broken upgrade step"
    fi
}

step_run_upgrade() {
    local status=0
    artisan capell:upgrade --force --no-interaction --dry-run >"$LOG_DIR/upgrade-dry-run.log" 2>&1
    artisan capell:upgrade --force --no-interaction >"$LOG_DIR/upgrade.log" 2>&1 || status=$?
    grep -E 'Running:|Done|Skipped|Failed|exit=' "$LOG_DIR/upgrade.log" || true
    ((status == 0)) || {
        echo "capell:upgrade exited $status"
        return 1
    }
    if [[ "$INJECT" == "destructive-migration" ]]; then
        run_destructive_migration
    fi
}

step_upgrade_is_settled() {
    artisan capell:upgrade --force --no-interaction >"$LOG_DIR/upgrade-second.log" 2>&1
    grep -q 'No pending upgrade steps.' "$LOG_DIR/upgrade-second.log" || {
        echo "upgrade steps were still pending after a successful upgrade"
        return 1
    }
    artisan migrate:status --no-interaction >"$LOG_DIR/migrate-status.log" 2>&1
    if grep -q 'Pending' "$LOG_DIR/migrate-status.log"; then
        echo "migrations were still pending after a successful upgrade:"
        grep 'Pending' "$LOG_DIR/migrate-status.log"
        return 1
    fi
}

step_data_survived() {
    snapshot_site after
    database_tool compare "$EVIDENCE_DIR/database-before.json" "$EVIDENCE_DIR/database-after.json" "$HELPERS/allowed-changes.json"
}

step_refresh_runtime() {
    cd "$APP_DIR"
    npm ci --no-audit --no-fund >"$LOG_DIR/runtime-refresh.log" 2>&1
    php artisan capell:frontend-after-install --apply --no-interaction >>"$LOG_DIR/runtime-refresh.log" 2>&1
    php artisan capell:runtime-refresh --no-interaction >>"$LOG_DIR/runtime-refresh.log" 2>&1
}

step_public_pages_render() {
    start_server
    pages_tool recheck "http://127.0.0.1:$PORT" "$EVIDENCE_DIR/pages-before.json" "$HELPERS/allowed-changes.json" public | tee "$LOG_DIR/pages-after.log"
    stop_server
}

# An upgrade may clear the stored pages, so once the upgrade guide is followed to its end and the
# pages were visited, every page that was stored before is stored again.
step_stored_again() {
    snapshot_site finished
    database_tool stored-again "$EVIDENCE_DIR/database-before.json" "$EVIDENCE_DIR/database-finished.json" "$HELPERS/allowed-changes.json"
}

step_admin_pages_render() {
    local base="http://127.0.0.1:$PORT" jar="$WORKDIR/admin-cookies.txt" admin
    admin="$(admin_path)"
    admin_page_uris >"$EVIDENCE_DIR/admin-paths-after.txt"
    start_server
    [[ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 60 "$base$admin/login")" == "200" ]] || {
        echo "the admin sign-in page does not render"
        return 1
    }
    administrator_session "$jar"
    pages_tool recheck "$base" "$EVIDENCE_DIR/admin-before.json" "$HELPERS/allowed-changes.json" admin "$EVIDENCE_DIR/admin-paths-after.txt" "$jar" | tee "$LOG_DIR/admin-after.log"
    stop_server
}

step_no_errors_logged() {
    local errors
    errors="$(error_log_lines)"
    if [[ -n "$errors" ]]; then
        echo "the upgraded site logged errors:"
        printf '%s\n' "$errors" | cut -c1-400 | head -n 20
        return 1
    fi
}

# Runs after the error-log step: a sign-in that already failed on the published release logs its
# error again here. That is the published release's defect, not the upgrade's, and this step fails
# the run with that cause named.
step_sign_in_as_before() {
    local before after
    before="$(cat "$EVIDENCE_DIR/sign-in-before")"
    start_server
    after="$(sign_in_status)"
    stop_server
    if [[ "$after" == "200" ]]; then
        echo "the administrator signs in"
    elif [[ "$before" == "200" ]]; then
        echo "the administrator signed in before the upgrade and gets status $after after it"
        return 1
    else
        echo "administrator sign-in already fails on the published release (status $before) and still does (status $after); see $(basename "$LOG_DIR")/before-upgrade for the error"
        return 1
    fi
}

# An application keeps the User model its starter kit made. The one of July 2026 names two classes
# that a later activity log dropped; Composer brings that version with the upgrade.
step_earlier_user_model() {
    local model="$APP_DIR/app/Models/User.php" status
    cp "$model" "$WORKDIR/User.php.before"
    cp "$HELPERS/fixtures/earlier-starter-user.txt" "$model"
    artisan about >"$LOG_DIR/earlier-user-model.log" 2>&1 || {
        cp "$WORKDIR/User.php.before" "$model"
        echo "artisan does not start with that User model"
        return 1
    }
    start_server
    status="$(sign_in_status)"
    stop_server
    cp "$WORKDIR/User.php.before" "$model"
    [[ "$status" == "200" ]] || {
        echo "with that User model the administrator's sign-in gets status $status"
        return 1
    }
    echo "artisan starts and the administrator signs in"
}

step_proof_broken_step() {
    local status=0
    seed_broken_step
    artisan capell:upgrade --force --no-interaction >"$LOG_DIR/proof-broken-step.log" 2>&1 || status=$?
    remove_broken_step
    grep -q 'Seeded upgrade-path failure.' "$LOG_DIR/proof-broken-step.log" || {
        echo "the seeded upgrade step never ran, so this proof shows nothing"
        return 1
    }
    ((status != 0)) || {
        echo "capell:upgrade exited 0 although an upgrade step threw"
        return 1
    }
    echo "capell:upgrade exited $status when an upgrade step threw"
}

step_proof_destructive_migration() {
    local table column
    read -r table column < <(database_tool pick-column "$EVIDENCE_DIR/database-before.json" "$HELPERS/allowed-changes.json")
    run_destructive_migration
    snapshot_site after-fault >/dev/null
    if database_tool compare "$EVIDENCE_DIR/database-before.json" "$EVIDENCE_DIR/database-after-fault.json" "$HELPERS/allowed-changes.json" >"$LOG_DIR/proof-destructive-migration.log" 2>&1; then
        echo "a migration dropped a populated column and the data check still passed"
        return 1
    fi
    grep -F "LOST: column $table.$column has gone" "$LOG_DIR/proof-destructive-migration.log" || {
        echo "the data check did not report the dropped column $table.$column"
        return 1
    }
}

write_summary() { # result line
    local table="" row
    table+=$'### Upgrade path\n\n'
    table+=$'| Step | Result | Time |\n|---|---|---|\n'
    for row in "${ROWS[@]+"${ROWS[@]}"}"; do
        table+="$row"$'\n'
    done
    table+="| **Total** | | **$(format_seconds "$TOTAL_MS")** |"$'\n\n'
    table+="$1"$'\n'
    if [[ -s "${EVIDENCE_DIR:-.}/warnings.txt" ]]; then
        table+=$'\nWarnings:\n\n'
        table+="$(sed 's/^/- /' "$EVIDENCE_DIR/warnings.txt")"$'\n'
    fi
    printf '%s\n' "$table"
    if [[ -n "$SUMMARY" ]]; then
        printf '%s\n' "$table" >>"$SUMMARY"
    fi
}

# Call this as a plain command, never inside `if`, `&&` or `||`: bash ignores `set -e` in those
# contexts, and a step whose middle command failed would then count as passed.
run_pipeline() {
    local entry label func start elapsed status result="" skipping=0 marker log
    ROWS=()
    TOTAL_MS=0
    FAILED_STEP=""

    for entry in "${STEPS[@]}"; do
        label="${entry%%|*}"
        func="${entry#*|}"
        if ((skipping)); then
            ROWS+=("| $label | skipped | |")
            continue
        fi
        printf '==> %s\n' "$label"
        marker="$(mktemp)"
        start="$(now_ms)"
        set +e
        (
            set -e
            "$func"
        )
        status=$?
        set -e
        elapsed=$(($(now_ms) - start))
        TOTAL_MS=$((TOTAL_MS + elapsed))
        if ((status == 0)); then
            ROWS+=("| $label | ok | $(format_seconds "$elapsed") |")
        else
            ROWS+=("| $label | failed | $(format_seconds "$elapsed") |")
            FAILED_STEP="$label"
            result="FAILED: \"$label\" failed. Logs: ${LOG_DIR:-not written}"
            skipping=1
            if [[ -n "$LOG_DIR" ]]; then
                while IFS= read -r log; do
                    printf '\n--- tail of %s ---\n' "$log"
                    tail -n 40 "$log"
                done < <(find "$LOG_DIR" -maxdepth 1 -name '*.log' -newer "$marker" | sort)
            fi
        fi
        rm -f "$marker"
    done

    if [[ -z "$result" ]]; then
        # Steps run in subshells, so the resolved release is read back from its evidence file.
        result="PASSED: the site upgraded cleanly from $(cat "${EVIDENCE_DIR:-.}/from-version" 2>/dev/null || echo 'the published release') in $(format_seconds "$TOTAL_MS")."
    fi
    write_summary "$result"

    [[ -z "$FAILED_STEP" ]]
}

main() {
    parse_args "$@"
    require_tools
    prepare_workdir
    use_offline_fonts
    trap cleanup EXIT
    run_pipeline
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    main "$@"
fi
