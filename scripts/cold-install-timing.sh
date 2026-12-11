#!/usr/bin/env bash
# Time a cold install of Capell into a new Laravel application, as a new developer sees it.
#
# Usage:
#   scripts/cold-install-timing.sh [options]
#
# Options:
#   --runs N            Number of cold runs (default: 5).
#   --package SPEC      Package for `composer require` (default: capell-app/capell). Add a
#                       constraint to time a given release, for example capell-app/capell:^1.2.
#   --workdir DIR       Scratch directory for the apps, caches and logs (default: a new temp
#                       directory, removed after a passing run and kept after a failing one).
#   --summary FILE      Append the markdown timing table here
#                       (default: $GITHUB_STEP_SUMMARY when set, otherwise only printed).
#   --keep              Keep the generated apps and caches after the run.
#   -h, --help          Show this help.
#
# Each run starts with empty Composer and npm caches: COMPOSER_CACHE_DIR and npm_config_cache
# point at new directories inside the run, so nothing is reused between runs and the
# developer's own caches are never read or cleared.
#
# Steps timed per run follow the install guide: `composer create-project laravel/laravel app`
# (the new application uses SQLite and a sync queue), `composer require <package>`,
# `php artisan capell:install --no-interaction --admin-email=...`, which also builds the frontend, then
# `php artisan capell:doctor` to prove the install is healthy.
# The report gives every run, then the median and p90 (nearest rank) of each step and of the total.
#
# COMPOSER_BIN and PHP_BIN override the `composer` and `php` executables.
#
# Exit codes: 0 every run passed, 1 a step failed, 2 usage error, 3 a required tool is missing.
#
# Local run:  heavy run -w 2 cold-install -- scripts/cold-install-timing.sh
# Test:       bash tests/Shell/cold-install-timing.sh

set -euo pipefail

RUNS=5
PACKAGE="capell-app/capell"
WORKDIR=""
SUMMARY="${GITHUB_STEP_SUMMARY:-}"
KEEP=0
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
PHP_BIN="${PHP_BIN:-php}"

STEP_NAMES=("composer create-project" "composer require" "php artisan capell:install" "php artisan capell:doctor")
INSTALL_EMAIL="cold-install@example.test"

usage() {
    sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

die_usage() {
    echo "cold-install-timing: $1" >&2
    echo "Run with --help for usage." >&2
    exit 2
}

need_value() { # option, remaining argument count
    [[ "$2" -ge 2 ]] || die_usage "$1 needs a value"
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --runs) need_value "$1" $#; RUNS="$2"; shift 2 ;;
        --package) need_value "$1" $#; PACKAGE="$2"; shift 2 ;;
        --workdir) need_value "$1" $#; WORKDIR="$2"; shift 2 ;;
        --summary) need_value "$1" $#; SUMMARY="$2"; shift 2 ;;
        --keep) KEEP=1; shift ;;
        -h | --help) usage; exit 0 ;;
        *) die_usage "unknown option $1" ;;
    esac
done

[[ "$RUNS" =~ ^[1-9][0-9]*$ ]] || die_usage "--runs must be a whole number of at least 1, got '$RUNS'"
[[ -n "$PACKAGE" ]] || die_usage "--package must not be empty"

for tool in "$COMPOSER_BIN" "$PHP_BIN"; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        echo "cold-install-timing: required tool '$tool' is not on PATH" >&2
        exit 3
    fi
done

AUTO_WORKDIR=0
if [[ -z "$WORKDIR" ]]; then
    WORKDIR="$(mktemp -d "${TMPDIR:-/tmp}/capell-cold-install.XXXXXX")"
    AUTO_WORKDIR=1
fi
mkdir -p "$WORKDIR"
WORKDIR="$(cd "$WORKDIR" && pwd)"

now_ms() {
    "$PHP_BIN" -r 'echo (int) round(microtime(true) * 1000);'
}

# Nearest-rank percentile of whole numbers: percentile P, then the values.
percentile() {
    local p="$1"
    shift
    printf '%s\n' "$@" | sort -n | awk -v p="$p" '
        { v[NR] = $1 }
        END {
            rank = int((p * NR + 99) / 100)
            if (rank < 1) rank = 1
            print v[rank]
        }'
}

seconds() { # milliseconds
    awk -v ms="$1" 'BEGIN { printf "%.1f", ms / 1000 }'
}

declare -a STEP0_MS=() STEP1_MS=() STEP2_MS=() STEP3_MS=() TOTAL_MS=()

run_step() { # log file, command...
    local log="$1"
    shift
    "$@" >"$log" 2>&1
}

# Runs one step of run $run in directory DIR, logging to LOG, and stops the script when it fails.
timed_step() { # description, directory, log name, command...
    local description="$1" dir="$2" log="$run_dir/$3"
    shift 3
    echo "Run $run of $RUNS: $description"
    if ! (cd "$dir" && run_step "$log" "$@"); then
        echo "cold-install-timing: run $run: $description failed; log kept at $log" >&2
        tail -n 20 "$log" >&2 || true
        exit 1
    fi
}

# Points the new application at SQLite and a sync queue, as the install guide does.
configure_env() { # application directory
    local env_file="$1/.env"
    touch "$1/database/database.sqlite"
    for setting in APP_URL=http://localhost:8000 DB_CONNECTION=sqlite QUEUE_CONNECTION=sync; do
        local key="${setting%%=*}"
        if grep -q "^${key}=" "$env_file"; then
            sed -i.bak "s#^${key}=.*#${setting}#" "$env_file"
        else
            echo "$setting" >>"$env_file"
        fi
    done
    rm -f "$env_file.bak"
}

for ((run = 1; run <= RUNS; run++)); do
    run_dir="$WORKDIR/run-$run"
    rm -rf "$run_dir"
    mkdir -p "$run_dir/composer-cache" "$run_dir/npm-cache"
    export COMPOSER_CACHE_DIR="$run_dir/composer-cache"
    export npm_config_cache="$run_dir/npm-cache"
    app="$run_dir/app"

    t0="$(now_ms)"
    timed_step "composer create-project laravel/laravel" "$run_dir" create-project.log \
        "$COMPOSER_BIN" create-project laravel/laravel app --no-interaction
    configure_env "$app"
    t1="$(now_ms)"
    timed_step "composer require $PACKAGE" "$app" composer-require.log \
        "$COMPOSER_BIN" require "$PACKAGE" --no-interaction
    t2="$(now_ms)"
    timed_step "php artisan capell:install" "$app" capell-install.log \
        "$PHP_BIN" artisan capell:install --no-interaction --admin-email="$INSTALL_EMAIL"
    t3="$(now_ms)"
    timed_step "php artisan capell:doctor" "$app" capell-doctor.log \
        "$PHP_BIN" artisan capell:doctor --no-interaction
    t4="$(now_ms)"

    STEP0_MS+=($((t1 - t0)))
    STEP1_MS+=($((t2 - t1)))
    STEP2_MS+=($((t3 - t2)))
    STEP3_MS+=($((t4 - t3)))
    TOTAL_MS+=($((t4 - t0)))

    if [[ "$KEEP" -eq 0 ]]; then
        rm -rf "$app" "$run_dir/composer-cache" "$run_dir/npm-cache"
    fi
done

report="$WORKDIR/report.md"
{
    echo "### Cold install of $PACKAGE into a new Laravel application ($RUNS runs, empty Composer and npm caches)"
    echo
    printf '| Run | %s | %s | %s | %s | Total |\n' "${STEP_NAMES[@]}"
    echo '| --- | ---: | ---: | ---: | ---: | ---: |'
    for ((i = 0; i < RUNS; i++)); do
        printf '| %d | %s s | %s s | %s s | %s s | %s s |\n' $((i + 1)) \
            "$(seconds "${STEP0_MS[$i]}")" "$(seconds "${STEP1_MS[$i]}")" "$(seconds "${STEP2_MS[$i]}")" \
            "$(seconds "${STEP3_MS[$i]}")" "$(seconds "${TOTAL_MS[$i]}")"
    done
    for p in 50 90; do
        label="median"
        [[ "$p" -eq 90 ]] && label="p90"
        printf '| %s | %s s | %s s | %s s | %s s | %s s |\n' "$label" \
            "$(seconds "$(percentile "$p" "${STEP0_MS[@]}")")" \
            "$(seconds "$(percentile "$p" "${STEP1_MS[@]}")")" \
            "$(seconds "$(percentile "$p" "${STEP2_MS[@]}")")" \
            "$(seconds "$(percentile "$p" "${STEP3_MS[@]}")")" \
            "$(seconds "$(percentile "$p" "${TOTAL_MS[@]}")")"
    done
} >"$report"

cat "$report"
if [[ -n "$SUMMARY" ]]; then
    cat "$report" >>"$SUMMARY"
fi

if [[ "$AUTO_WORKDIR" -eq 1 && "$KEEP" -eq 0 ]]; then
    rm -rf "$WORKDIR"
fi
