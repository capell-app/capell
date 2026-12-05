#!/usr/bin/env bash
# Time a cold install of the Capell starter kit, as a new developer sees it.
#
# Usage:
#   scripts/cold-install-timing.sh [options]
#
# Options:
#   --runs N            Number of cold runs (default: 5).
#   --kit NAME          Starter kit for `laravel new --using` (default: capell-app/starter-kit).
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
# Steps timed per run: `laravel new <app> --using=<kit>`, which installs Capell through the kit's
# post-create `starter:install`, then `php artisan capell:doctor` to prove the install is healthy.
# A second `capell:install` is not timed: the documented starter kit path never runs one.
# The report gives every run, then the median and p90 (nearest rank) of each step and of the total.
#
# LARAVEL_BIN and PHP_BIN override the `laravel` and `php` executables.
#
# Exit codes: 0 every run passed, 1 a step failed, 2 usage error, 3 a required tool is missing.
#
# Local run:  heavy run -w 2 cold-install -- scripts/cold-install-timing.sh
# Test:       bash tests/Shell/cold-install-timing.sh

set -euo pipefail

RUNS=5
KIT="capell-app/starter-kit"
WORKDIR=""
SUMMARY="${GITHUB_STEP_SUMMARY:-}"
KEEP=0
LARAVEL_BIN="${LARAVEL_BIN:-laravel}"
PHP_BIN="${PHP_BIN:-php}"

STEP_NAMES=("laravel new --using (includes starter:install)" "php artisan capell:doctor")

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
        --kit) need_value "$1" $#; KIT="$2"; shift 2 ;;
        --workdir) need_value "$1" $#; WORKDIR="$2"; shift 2 ;;
        --summary) need_value "$1" $#; SUMMARY="$2"; shift 2 ;;
        --keep) KEEP=1; shift ;;
        -h | --help) usage; exit 0 ;;
        *) die_usage "unknown option $1" ;;
    esac
done

[[ "$RUNS" =~ ^[1-9][0-9]*$ ]] || die_usage "--runs must be a whole number of at least 1, got '$RUNS'"
[[ -n "$KIT" ]] || die_usage "--kit must not be empty"

for tool in "$LARAVEL_BIN" "$PHP_BIN"; do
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

declare -a STEP0_MS=() STEP1_MS=() TOTAL_MS=()

run_step() { # log file, command...
    local log="$1"
    shift
    "$@" >"$log" 2>&1
}

for ((run = 1; run <= RUNS; run++)); do
    run_dir="$WORKDIR/run-$run"
    rm -rf "$run_dir"
    mkdir -p "$run_dir/composer-cache" "$run_dir/npm-cache"
    export COMPOSER_CACHE_DIR="$run_dir/composer-cache"
    export npm_config_cache="$run_dir/npm-cache"

    echo "Run $run of $RUNS: laravel new --using=$KIT"
    start="$(now_ms)"
    if ! (cd "$run_dir" && run_step "$run_dir/laravel-new.log" "$LARAVEL_BIN" new app --using="$KIT" --no-interaction); then
        echo "cold-install-timing: run $run: laravel new failed; log kept at $run_dir/laravel-new.log" >&2
        tail -n 20 "$run_dir/laravel-new.log" >&2 || true
        exit 1
    fi
    middle="$(now_ms)"

    echo "Run $run of $RUNS: php artisan capell:doctor"
    if ! (cd "$run_dir/app" && run_step "$run_dir/capell-doctor.log" "$PHP_BIN" artisan capell:doctor --no-interaction); then
        echo "cold-install-timing: run $run: capell:doctor failed; log kept at $run_dir/capell-doctor.log" >&2
        tail -n 20 "$run_dir/capell-doctor.log" >&2 || true
        exit 1
    fi
    end="$(now_ms)"

    STEP0_MS+=($((middle - start)))
    STEP1_MS+=($((end - middle)))
    TOTAL_MS+=($((end - start)))

    if [[ "$KEEP" -eq 0 ]]; then
        rm -rf "$run_dir/app" "$run_dir/composer-cache" "$run_dir/npm-cache"
    fi
done

report="$WORKDIR/report.md"
{
    echo "### Cold install of $KIT ($RUNS runs, empty Composer and npm caches)"
    echo
    printf '| Run | %s | %s | Total |\n' "${STEP_NAMES[0]}" "${STEP_NAMES[1]}"
    echo '| --- | ---: | ---: | ---: |'
    for ((i = 0; i < RUNS; i++)); do
        printf '| %d | %s s | %s s | %s s |\n' $((i + 1)) "$(seconds "${STEP0_MS[$i]}")" "$(seconds "${STEP1_MS[$i]}")" "$(seconds "${TOTAL_MS[$i]}")"
    done
    for p in 50 90; do
        label="median"
        [[ "$p" -eq 90 ]] && label="p90"
        printf '| %s | %s s | %s s | %s s |\n' "$label" \
            "$(seconds "$(percentile "$p" "${STEP0_MS[@]}")")" \
            "$(seconds "$(percentile "$p" "${STEP1_MS[@]}")")" \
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
