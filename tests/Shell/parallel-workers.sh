#!/usr/bin/env bash
# Pint and Rector start as many parallel workers as the heavy run holds slots, not one per core. Catches the release
# preflight (weight 3) starting about 12 Pint workers and a commit hook starting six Rector workers, load 80.
# ROOT_UNDER_TEST overrides the checkout under test (to prove the test fails without the fix).
set -euo pipefail
root="${ROOT_UNDER_TEST:-$(cd "$(dirname "$0")/../.." && pwd -P)}"
php="${PHP_BINARY:-php}"
fail() { echo "FAIL: $*" >&2; exit 1; }
workers() { env -u HEAVY_SLOT_OWNER -u HEAVY_WEIGHT "$@" "$php" "$root/scripts/parallel-workers.php"; }

[ "$(workers 'HEAVY_SLOT_OWNER={"slots":[4,5,6]}' HEAVY_WEIGHT=9)" = 3 ] || fail 'the slots a run holds are not the cap'
[ "$(workers HEAVY_WEIGHT=3)" = 3 ] || fail 'HEAVY_WEIGHT is not the fallback'
[ "$(workers 'HEAVY_SLOT_OWNER=not json')" = 2 ] || fail 'an unreadable lease must fall back to 2'
[ "$(workers)" = 2 ] || fail 'outside heavy the cap must be 2'

# The scripts really pass the cap, started the way Composer leaves PHP_BINARY set (not with @php): run each script's
# text in a scratch checkout whose Pint only prints its arguments.
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
mkdir -p "$scratch/vendor/bin" "$scratch/scripts"
cp "$root/scripts/parallel-workers.php" "$scratch/scripts/"
printf '%s\n' '<?php echo implode(" ", array_slice($argv, 1)), PHP_EOL;' > "$scratch/vendor/bin/pint"
for script in cs:fix cs:check; do
    command="$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["scripts"][sys.argv[2]])' "$root/composer.json" "$script")"
    [[ "$command" != @php* ]] || fail "$script must start with \"\$PHP_BINARY\", Composer leaves it unset after @php"
    output="$(cd "$scratch" && env -u HEAVY_SLOT_OWNER PHP_BINARY="$php" HEAVY_WEIGHT=3 sh -c "$command")"
    [[ "$output" == *'--max-processes=3'* ]] || fail "$script does not cap Pint at the heavy weight: $output"
done
grep -qF -- '--max-processes=' "$root/scripts/lint-changed.sh" || fail 'lint-changed.sh must cap Pint'
grep -qF "getenv('HEAVY_SLOT_OWNER')" "$root/rector.php" || fail 'rector.php must follow the heavy slots'
echo 'PASS: Pint and Rector workers follow the heavy slots'
