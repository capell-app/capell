#!/usr/bin/env bash
# A whole-repository Rector run (composer rector, rector:all, rector:all:check) is refused outside heavy and CI,
# naming the heavy command, while a run with paths, inside heavy or in CI starts; rector.php caps the workers at
# CAPELL_RECTOR_WORKERS, else the heavy slots held, else 2. Catches a lane starting eight Rector workers over all of Core outside the shared
# queue (2026-12-08: host load past 30), and the composer scripts or the cap drifting back.
# ROOT_UNDER_TEST overrides the checkout under test (to prove the test fails without the fix).
set -euo pipefail
root="${ROOT_UNDER_TEST:-$(cd "$(dirname "$0")/../.." && pwd -P)}"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
failures=0
fail() { echo "FAIL: $*" >&2; failures=$((failures + 1)); }

mkdir -p "$scratch/repo/scripts" "$scratch/bin"
cp "$root/scripts/rector-all.sh" "$scratch/repo/scripts/rector-all.sh" 2> /dev/null || fail 'scripts/rector-all.sh is missing'
cat > "$scratch/bin/php" <<'FAKE'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$RECORD"
FAKE
chmod +x "$scratch/bin/php"

# run <name> <environment...> -- <arguments...>: the guard with a fake php, outside heavy and CI unless set.
run() {
    local name="$1"; shift
    local environment=()
    while [[ "$1" != -- ]]; do environment+=("$1"); shift; done
    shift
    rm -f "$scratch/record"
    (cd "$scratch/repo" && env -u HEAVY_SLOT_OWNER -u CI -u GITHUB_ACTIONS -u CAPELL_RECTOR_WORKERS -u PHP_BINARY \
        PATH="$scratch/bin:$PATH" RECORD="$scratch/record" ${environment[@]+"${environment[@]}"} \
        bash scripts/rector-all.sh "$@" > "$scratch/$name.out" 2>&1)
}

refused() {
    local name="$1" expected="$2"; shift 2
    if run "$name" "$@"; then fail "$name: started outside heavy"; fi
    [[ -f "$scratch/record" ]] && fail "$name: Rector ran although the run was refused"
    grep -qF -- "$expected" "$scratch/$name.out" || fail "$name: the refusal does not name '$expected': $(cat "$scratch/$name.out")"
}

started() {
    local name="$1" expected="$2"; shift 2
    run "$name" "$@" || fail "$name: refused: $(cat "$scratch/$name.out")"
    grep -qF -- "$expected" "$scratch/record" 2> /dev/null || fail "$name: Rector was not run as '$expected'"
}

refused whole-repo 'heavy run -w 3 core-rector -- composer rector' --
# The refusal states the workers the suggested heavy run gives it (one per slot), not a stale default.
grep -qF 'it starts 3 workers' "$scratch/whole-repo.out" || fail "the refusal must say 3 workers for the suggested -w 3: $(cat "$scratch/whole-repo.out")"
refused whole-repo-dry-run 'heavy run -w 3 core-rector -- composer rector:all:check' -- --dry-run
refused config-value-is-not-a-path 'composer rector' -- --config rector.php
refused more-workers 'heavy run -w 6 core-rector' CAPELL_RECTOR_WORKERS=8 --
started inside-heavy 'vendor/bin/rector --no-progress-bar' 'HEAVY_SLOT_OWNER={"token":"t"}' --
started in-ci 'vendor/bin/rector --no-progress-bar --dry-run' CI=true -- --dry-run
started with-paths 'vendor/bin/rector --no-progress-bar packages/core/src/Example.php' -- packages/core/src/Example.php

scripts="$(python3 -c 'import json, sys; s = json.load(open(sys.argv[1]))["scripts"]; print(s.get("rector")); print(s.get("rector:all")); print(s.get("rector:all:check"))' "$root/composer.json")"
[[ "$scripts" == $'@rector:all\nbash ./scripts/rector-all.sh\nbash ./scripts/rector-all.sh --dry-run' ]] \
    || fail "composer rector, rector:all and rector:all:check must go through scripts/rector-all.sh: $scripts"
grep -qF "getenv('CAPELL_RECTOR_WORKERS') ?: count((array) (json_decode((string) getenv('HEAVY_SLOT_OWNER'), true)['slots'] ?? [])) ?: 2" "$root/rector.php" \
    || fail 'rector.php must cap the workers at CAPELL_RECTOR_WORKERS, else the heavy slots, else 2'

if (( failures > 0 )); then
    exit 1
fi
echo PASS
