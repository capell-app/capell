#!/usr/bin/env bash
# Argument handling, cold caches and the median/p90 report of scripts/cold-install-timing.sh.
# `laravel` and `php` are fakes that advance a shared clock, so timings are exact and the run takes seconds.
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

LARAVEL_BIN="$scratch/no-such-laravel" bash "$script" --runs 1 --workdir "$scratch/missing" >"$scratch/tool.out" 2>&1
check 'missing laravel exits 3' 3 $?

# Fakes. The clock is a file of milliseconds; each fake step adds its next scripted duration.
bin="$scratch/bin"
mkdir -p "$bin"
echo 0 >"$scratch/clock"
printf '%s\n' 1000 5000 2000 4000 3000 >"$scratch/new-durations"
printf '%s\n' 300 100 500 200 400 >"$scratch/install-durations"

cat >"$bin/fake-laravel" <<'FAKE'
#!/usr/bin/env bash
set -euo pipefail
s="$FAKE_SCRATCH"
[[ "$1" == new && "$2" == app && "$3" == --using=* ]] || { echo "unexpected args $*" >&2; exit 9; }
[[ -z "$(ls -A "$COMPOSER_CACHE_DIR")" ]] || { echo "composer cache not empty" >&2; exit 8; }
[[ -z "$(ls -A "$npm_config_cache")" ]] || { echo "npm cache not empty" >&2; exit 8; }
echo "$COMPOSER_CACHE_DIR" >>"$s/caches"
touch "$COMPOSER_CACHE_DIR/filled" "$npm_config_cache/filled"
if [[ -n "${FAKE_FAIL_NEW:-}" ]]; then echo boom >&2; exit 7; fi
mkdir -p app
d="$(head -n 1 "$s/new-durations")"; sed -i.bak 1d "$s/new-durations"
echo $(( $(cat "$s/clock") + d )) >"$s/clock"
FAKE

cat >"$bin/fake-php" <<'FAKE'
#!/usr/bin/env bash
set -euo pipefail
s="$FAKE_SCRATCH"
if [[ "$1" == -r ]]; then cat "$s/clock"; exit 0; fi
[[ "$1" == artisan && "$2" == capell:doctor ]] || { echo "unexpected args $*" >&2; exit 9; }
d="$(head -n 1 "$s/install-durations")"; sed -i.bak 1d "$s/install-durations"
echo $(( $(cat "$s/clock") + d )) >"$s/clock"
FAKE
chmod +x "$bin/fake-laravel" "$bin/fake-php"

mkdir -p "$scratch/own-cache"
touch "$scratch/own-cache/keep-me"

FAKE_SCRATCH="$scratch" LARAVEL_BIN="$bin/fake-laravel" PHP_BIN="$bin/fake-php" COMPOSER_CACHE_DIR="$scratch/own-cache" \
    bash "$script" --workdir "$scratch/work" --summary "$scratch/summary.md" >"$scratch/run.out" 2>&1
check 'five passing runs exit 0' 0 $?
check 'each run used its own cache directory' 5 "$(sort -u "$scratch/caches" | wc -l | tr -d ' ')"
check "the developer's own cache is untouched" yes "$([[ -f "$scratch/own-cache/keep-me" ]] && echo yes || echo no)"
contains 'run 2 row' "$scratch/run.out" '| 2 | 5.0 s | 0.1 s | 5.1 s |'
contains 'median row' "$scratch/run.out" '| median | 3.0 s | 0.3 s | 3.4 s |'
contains 'p90 row' "$scratch/run.out" '| p90 | 5.0 s | 0.5 s | 5.1 s |'
contains 'summary file gets the table' "$scratch/summary.md" '| median | 3.0 s | 0.3 s | 3.4 s |'

FAKE_SCRATCH="$scratch" FAKE_FAIL_NEW=1 LARAVEL_BIN="$bin/fake-laravel" PHP_BIN="$bin/fake-php" \
    bash "$script" --runs 1 --workdir "$scratch/failing" >"$scratch/fail.out" 2>&1
check 'a failing step exits 1' 1 $?
contains 'the failure names the step and keeps its log' "$scratch/fail.out" 'laravel new failed; log kept at'

if [[ "$failures" -gt 0 ]]; then
    echo "$failures check(s) failed"
    exit 1
fi
echo 'all checks passed'
