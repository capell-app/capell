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
grep -qF '3 workers' "$scratch/whole-repo.out" || fail "the refusal must say 3 workers for the suggested -w 3: $(cat "$scratch/whole-repo.out")"
refused whole-repo-dry-run 'heavy run -w 3 core-rector -- composer rector:all:check' -- --dry-run
refused config-value-is-not-a-path 'composer rector' -- --config rector.php
refused more-workers 'heavy run -w 6 core-rector' CAPELL_RECTOR_WORKERS=8 --
started inside-heavy 'vendor/bin/rector --no-progress-bar' 'HEAVY_SLOT_OWNER={"token":"t"}' --
started in-ci 'vendor/bin/rector --no-progress-bar --dry-run' CI=true -- --dry-run
started with-paths 'vendor/bin/rector --no-progress-bar packages/core/src/Example.php' -- packages/core/src/Example.php

scripts="$(python3 -c 'import json, sys; s = json.load(open(sys.argv[1]))["scripts"]; print(s.get("rector")); print(s.get("rector:all")); print(s.get("rector:all:check"))' "$root/composer.json")"
[[ "$scripts" == $'@rector:all\nbash ./scripts/rector-all.sh\nbash ./scripts/rector-all.sh --dry-run' ]] \
    || fail "composer rector, rector:all and rector:all:check must go through scripts/rector-all.sh: $scripts"

# The workers rector.php really asks for. This job installs no vendor/, so a stand-in takes the configuration's calls.
cat > "$scratch/workers.php" <<'PHP'
<?php
namespace Rector\Config {
    final class RectorConfig
    {
        public static function configure(): self { return new self(); }

        public function __call(string $method, array $arguments): self
        {
            if ($method === 'withParallel') {
                echo $arguments['maxNumberOfProcess'] ?? $arguments[1] ?? 'no cap';
            }

            return $this;
        }
    }
}

namespace {
    preg_match_all('/LaravelSetList::(\w+)/', (string) file_get_contents($argv[1]), $sets);
    eval('namespace RectorLaravel\Set; final class LaravelSetList { ' . implode(' ', array_map(
        static fn (string $set): string => "public const {$set} = '{$set}';",
        array_unique($sets[1]),
    )) . ' }');
    require $argv[1];
}
PHP
workers() { env -u HEAVY_SLOT_OWNER -u CAPELL_RECTOR_WORKERS "$@" "${PHP_BINARY:-php}" "$scratch/workers.php" "$root/rector.php"; }
[ "$(workers)" = 2 ] || fail "outside heavy Rector must start 2 workers, not '$(workers)'"
[ "$(workers 'HEAVY_SLOT_OWNER={"slots":[1,2,3]}')" = 3 ] || fail 'Rector does not follow the three heavy slots the run holds'
[ "$(workers 'HEAVY_SLOT_OWNER={"slots":[1,2,3]}' CAPELL_RECTOR_WORKERS=5)" = 5 ] || fail 'CAPELL_RECTOR_WORKERS does not override the slots'

if (( failures > 0 )); then
    exit 1
fi
echo PASS
