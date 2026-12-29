#!/usr/bin/env bash
# Pint starts as many parallel workers as the heavy run holds slots, not one per core. Catches the release
# preflight (weight 3) starting about 12 Pint workers, load 80.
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
# The changed-files script, run on one new PHP file with the same Pint. The workers Rector starts are checked in
# rector-all-heavy-guard.sh.
cp "$root/scripts/lint-changed.sh" "$scratch/scripts/"
printf '#!/bin/sh\n' > "$scratch/scripts/check-php-syntax.sh"
{ printf '#!%s\n' "$(command -v "$php")"; cat "$scratch/vendor/bin/pint"; } > "$scratch/pint"
mv "$scratch/pint" "$scratch/vendor/bin/pint"
chmod +x "$scratch/vendor/bin/pint" "$scratch/scripts/check-php-syntax.sh"
printf '<?php\n' > "$scratch/Changed.php"
output="$(cd "$scratch" && while read -r variable; do unset "$variable"; done < <(git rev-parse --local-env-vars) \
    && git init -q && git -c user.name=Test -c user.email=test@example.test -c core.hooksPath= commit -q --allow-empty -m base \
    && env -u HEAVY_SLOT_OWNER PHP_BINARY="$php" HEAVY_WEIGHT=3 bash scripts/lint-changed.sh)"
[[ "$output" == *'--max-processes=3'*'Changed.php'* ]] || fail "lint-changed.sh does not cap Pint at the heavy weight: $output"
echo 'PASS: Pint workers follow the heavy slots'
