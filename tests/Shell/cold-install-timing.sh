#!/usr/bin/env bash
# Argument handling, cold caches and the median/p90 report of scripts/cold-install-timing.sh.
# `composer` and `php` are fakes that advance a shared clock, so timings are exact and the run takes seconds.
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
script="${COLD_INSTALL_TIMING_SCRIPT:-$root/scripts/cold-install-timing.sh}"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
failures=0

check() { # description, expected, actual
    if [[ "$2" == "$3" ]]; then
        printf 'ok   %s\n' "$1"
    else
        printf 'FAIL %s (expected %s, got %s)\n' "$1" "$2" "$3"
        failures=$((failures + 1))
    fi
}

contains() { # description, file, needle
    if grep -qF -- "$3" "$2"; then
        printf 'ok   %s\n' "$1"
    else
        printf 'FAIL %s (missing "%s" in %s)\n' "$1" "$3" "$2"
        failures=$((failures + 1))
    fi
}

bash "$script" --help >"$scratch/help.out" 2>&1
check 'help exits 0' 0 $?
contains 'help prints usage' "$scratch/help.out" 'Usage:'

bash "$script" --nonsense >"$scratch/unknown.out" 2>&1
check 'unknown option exits 2' 2 $?
contains 'unknown option is named' "$scratch/unknown.out" '--nonsense'

bash "$script" --runs 0 >"$scratch/zero.out" 2>&1
check 'zero runs exits 2' 2 $?

bash "$script" --runs >"$scratch/novalue.out" 2>&1
check 'option without a value exits 2' 2 $?

COMPOSER_BIN="$scratch/no-such-composer" bash "$script" --runs 1 --workdir "$scratch/missing" >"$scratch/tool.out" 2>&1
check 'missing composer exits 3' 3 $?

bash "$script" --kit capell-app/starter-kit >"$scratch/kit.out" 2>&1
check 'the retired starter kit option is refused' 2 $?

# Fakes. The clock is a file of milliseconds; each fake step adds its next scripted duration.
bin="$scratch/bin"
mkdir -p "$bin"
echo 0 >"$scratch/clock"
printf '%s\n' 1000 5000 2000 4000 3000 >"$scratch/create-durations"
printf '%s\n' 10000 30000 20000 50000 40000 >"$scratch/require-durations"
printf '%s\n' 7000 9000 6000 8000 10000 >"$scratch/install-durations"
printf '%s\n' 300 100 500 200 400 >"$scratch/doctor-durations"

cat >"$bin/advance" <<'FAKE'
#!/usr/bin/env bash
# Advances the clock by the next duration in the named list.
s="$FAKE_SCRATCH"
d="$(head -n 1 "$s/$1-durations")"; sed -i.bak 1d "$s/$1-durations"
echo $(( $(cat "$s/clock") + d )) >"$s/clock"
FAKE

cat >"$bin/fake-composer" <<'FAKE'
#!/usr/bin/env bash
set -euo pipefail
s="$FAKE_SCRATCH"
case "$1 ${2:-}" in
    "create-project laravel/laravel")
        [[ "$3" == app ]] || { echo "unexpected args $*" >&2; exit 9; }
        [[ -z "$(ls -A "$COMPOSER_CACHE_DIR")" ]] || { echo "composer cache not empty" >&2; exit 8; }
        [[ -z "$(ls -A "$npm_config_cache")" ]] || { echo "npm cache not empty" >&2; exit 8; }
        echo "$COMPOSER_CACHE_DIR" >>"$s/caches"
        touch "$COMPOSER_CACHE_DIR/filled" "$npm_config_cache/filled"
        if [[ -n "${FAKE_FAIL_CREATE:-}" ]]; then echo boom >&2; exit 7; fi
        mkdir -p app/database
        printf '%s\n' APP_URL=http://localhost DB_CONNECTION=mysql >app/.env
        "$s/bin/advance" create
        ;;
    "require "*)
        [[ "$2" == "$FAKE_EXPECT_PACKAGE" ]] || { echo "unexpected package $2" >&2; exit 9; }
        grep -qx DB_CONNECTION=sqlite .env && grep -qx QUEUE_CONNECTION=sync .env \
            && grep -qx APP_URL=http://localhost:8000 .env && [[ -f database/database.sqlite ]] \
            || { echo "application not configured" >&2; exit 6; }
        echo require >>"$s/order"
        "$s/bin/advance" require
        ;;
    *) echo "unexpected args $*" >&2; exit 9 ;;
esac
FAKE

cat >"$bin/fake-php" <<'FAKE'
#!/usr/bin/env bash
set -euo pipefail
s="$FAKE_SCRATCH"
if [[ "$1" == -r ]]; then cat "$s/clock"; exit 0; fi
case "$1 $2" in
    "artisan capell:install")
        [[ "$*" == *--no-interaction* && "$*" == *--admin-email=* ]] || { echo "unattended install needs --admin-email: $*" >&2; exit 9; }
        echo install >>"$s/order"
        "$s/bin/advance" install
        ;;
    "artisan capell:doctor")
        echo doctor >>"$s/order"
        "$s/bin/advance" doctor
        ;;
    *) echo "unexpected args $*" >&2; exit 9 ;;
esac
FAKE
chmod +x "$bin/advance" "$bin/fake-composer" "$bin/fake-php"

mkdir -p "$scratch/own-cache"
touch "$scratch/own-cache/keep-me"

FAKE_SCRATCH="$scratch" FAKE_EXPECT_PACKAGE=capell-app/capell COMPOSER_BIN="$bin/fake-composer" PHP_BIN="$bin/fake-php" \
    COMPOSER_CACHE_DIR="$scratch/own-cache" \
    bash "$script" --workdir "$scratch/work" --summary "$scratch/summary.md" >"$scratch/run.out" 2>&1
check 'five passing runs exit 0' 0 $?
check 'each run used its own cache directory' 5 "$(sort -u "$scratch/caches" | wc -l | tr -d ' ')"
check "the developer's own cache is untouched" yes "$([[ -f "$scratch/own-cache/keep-me" ]] && echo yes || echo no)"
check 'require, install and doctor run in that order' 'require install doctor' "$(head -n 3 "$scratch/order" | tr '\n' ' ' | sed 's/ $//')"
contains 'run 2 row' "$scratch/run.out" '| 2 | 5.0 s | 30.0 s | 9.0 s | 0.1 s | 44.1 s |'
contains 'median row' "$scratch/run.out" '| median | 3.0 s | 30.0 s | 8.0 s | 0.3 s |'
contains 'p90 row' "$scratch/run.out" '| p90 | 5.0 s | 50.0 s | 10.0 s | 0.5 s |'
contains 'summary file gets the table' "$scratch/summary.md" '| median | 3.0 s | 30.0 s | 8.0 s | 0.3 s |'

printf '%s\n' 1000 >"$scratch/create-durations"
printf '%s\n' 1000 >"$scratch/require-durations"
printf '%s\n' 1000 >"$scratch/install-durations"
printf '%s\n' 1000 >"$scratch/doctor-durations"
FAKE_SCRATCH="$scratch" FAKE_EXPECT_PACKAGE='capell-app/capell:^1.2' COMPOSER_BIN="$bin/fake-composer" PHP_BIN="$bin/fake-php" \
    bash "$script" --runs 1 --package 'capell-app/capell:^1.2' --workdir "$scratch/pinned" >"$scratch/pinned.out" 2>&1
check 'a pinned package is required as given' 0 $?

FAKE_SCRATCH="$scratch" FAKE_FAIL_CREATE=1 COMPOSER_BIN="$bin/fake-composer" PHP_BIN="$bin/fake-php" \
    bash "$script" --runs 1 --workdir "$scratch/failing" >"$scratch/fail.out" 2>&1
check 'a failing step exits 1' 1 $?
contains 'the failure names the step and keeps its log' "$scratch/fail.out" 'composer create-project laravel/laravel failed; log kept at'

if [[ "$failures" -gt 0 ]]; then
    echo "$failures check(s) failed"
    exit 1
fi
echo 'all checks passed'
