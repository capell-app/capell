#!/usr/bin/env bash
# Run tests against the newest dependencies composer.json allows, as the nightly run does.
#
#   scripts/latest-dependencies-check.sh [pest path...]
#   scripts/latest-dependencies-check.sh --diff-locks <locked composer.lock> <updated composer.lock>
#
# Pull requests and the merge queue install composer.lock. The nightly run tests the newest allowed
# releases (`prepare-test-all-dependencies.php --dependencies=latest`), and the Dependency update
# pull request workflow proposes new Filament releases. Use this to reproduce a nightly failure, or
# to try a branch against a release before its lock update lands. Until the queue installed the lock,
# Filament 5.12.5 failed ExtensionsPageTest in the queue for every PR (Core #1653, #1657, 2026-12-06).
#
# This builds a throwaway worktree of HEAD outside the checkout, updates its dependencies exactly as
# the nightly run does, prints every package whose version moved from the lock, and runs the given Pest
# paths there (default: the test files this branch changes against origin/main). The checkout, its
# lock and its vendor tree are never touched, and the worktree is removed on exit.
#
# Exit codes: 0 passed; 1 tests failed; 2 usage or setup failure; 3 nothing to run (no test files given or
# changed), which is never a pass.
set -uo pipefail

diff_locks() {
    local locked="$1" updated="$2"
    jq -rn --slurpfile a "$locked" --slurpfile b "$updated" '
        def versions(lock): [(lock.packages // []), (lock["packages-dev"] // [])] | add | map({(.name): .version}) | add // {};
        (versions($a[0])) as $old | (versions($b[0])) as $new
        | (($old + $new) | keys[]) as $name
        | select($old[$name] != $new[$name])
        | "\($name) \($old[$name] // "(new)") -> \($new[$name] // "(removed)")"'
}

command -v jq >/dev/null 2>&1 || { echo "latest-dependencies: jq is required" >&2; exit 2; }

if [[ "${1:-}" == "--diff-locks" ]]; then
    [[ $# -eq 3 && -f "$2" && -f "$3" ]] || { echo "usage: $0 --diff-locks <locked> <updated>" >&2; exit 2; }
    diff_locks "$2" "$3"
    exit 0
fi

root="$(git rev-parse --show-toplevel 2>/dev/null)" || { echo "run inside a Capell Core checkout" >&2; exit 2; }
cd "$root" || exit 2

paths=("$@")
if [[ ${#paths[@]} -eq 0 ]]; then
    if ! changed="$(git diff --name-only --diff-filter=d origin/main...HEAD -- '*Test.php')"; then
        echo "latest-dependencies: could not compare with origin/main; fetch it or pass test paths" >&2
        exit 2
    fi
    while IFS= read -r file; do [[ -n "$file" ]] && paths+=("$file"); done <<<"$changed"
fi
if [[ ${#paths[@]} -eq 0 ]]; then
    echo "latest-dependencies: no test files changed against origin/main and none given; nothing ran" >&2
    exit 3
fi
if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
    echo "latest-dependencies: uncommitted changes are not tested; this runs the committed HEAD" >&2
fi

scratch="$(mktemp -d "${TMPDIR:-/tmp}/capell-latest-deps.XXXXXX")"
work="$scratch/checkout"
cleanup() {
    git -C "$root" worktree remove --force "$work" >/dev/null 2>&1
    rm -rf "$scratch"
}
trap cleanup EXIT

git -C "$root" worktree add --quiet --detach "$work" HEAD || { echo "could not create the throwaway worktree" >&2; exit 2; }
cd "$work" || exit 2
cp composer.lock "$scratch/composer.lock.locked"

echo "latest-dependencies: updating dependencies as the nightly run does (this takes a few minutes)"
if ! php scripts/prepare-test-all-dependencies.php --laravel=13.* --testbench=11.* --dependencies=latest >"$scratch/update.log" 2>&1; then
    tail -20 "$scratch/update.log" >&2
    echo "latest-dependencies: the dependency update failed" >&2
    exit 2
fi

moved="$(diff_locks "$scratch/composer.lock.locked" composer.lock)"
if [[ -n "$moved" ]]; then
    echo "latest-dependencies: versions the nightly run tests that the lock does not:"
    sed 's/^/  /' <<<"$moved"
else
    echo "latest-dependencies: the newest dependencies match the lock"
fi

echo "latest-dependencies: running ${paths[*]}"
php -d memory_limit=2G vendor/bin/pest --configuration=phpunit.xml --fail-on-empty-test-suite "${paths[@]}"
status=$?
if ((status != 0)); then
    echo "latest-dependencies: FAILED on the newest dependencies; the next lock update needs a fix first" >&2
    exit 1
fi
echo "latest-dependencies: passed on the newest dependencies"
