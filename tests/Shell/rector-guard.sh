#!/usr/bin/env bash
# composer rector refuses a run over the whole repository outside heavy, and runs over given paths or inside heavy.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
guard="$root/scripts/rector-guard.sh"
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
fake="$fixture/rector"
printf '#!/usr/bin/env bash\nprintf "%%s\\n" "$@" > "%s/called"\n' "$fixture" > "$fake"
chmod +x "$fake"
export PHP_BINARY=/usr/bin/env CAPELL_RECTOR_BIN="$fake"
unset HEAVY_SLOT_OWNER
fail() { echo "FAIL: $*" >&2; exit 1; }

# Whole repository outside heavy: refused, with the routes that work, and rector never starts.
set +e; output=$(bash "$guard" 2>&1); status=$?; set -e
[[ $status -eq 2 ]] || fail "a bare run should exit 2, got $status"
[[ "$output" == *"heavy run -w 4 rector-all -- composer rector"* ]] || fail "the refusal should name the heavy command: $output"
[[ ! -e "$fixture/called" ]] || fail "rector ran on a refused run"

# Options alone still mean the whole repository.
set +e; bash "$guard" --dry-run >/dev/null 2>&1; status=$?; set -e
[[ $status -eq 2 && ! -e "$fixture/called" ]] || fail "--dry-run without paths should be refused, got $status"

# Paths given: runs now, passing the arguments through.
bash "$guard" --dry-run packages/example/src/Thing.php
[[ "$(cat "$fixture/called")" == $'--no-progress-bar\n--dry-run\npackages/example/src/Thing.php' ]] || fail "paths run: $(cat "$fixture/called")"
rm "$fixture/called"

# Inside heavy (it exports HEAVY_SLOT_OWNER to the admitted command): the whole repository runs.
HEAVY_SLOT_OWNER='{"token": "fixture"}' bash "$guard"
[[ "$(cat "$fixture/called")" == '--no-progress-bar' ]] || fail "heavy run: $(cat "$fixture/called")"

echo "rector-guard: ok"
