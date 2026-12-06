#!/usr/bin/env bash
# scripts/latest-dependencies-check.sh must name every package the nightly run's `composer update`
# moves away from the lock. Bug caught: Filament 5.12.4 -> 5.12.5 failed the queue for every PR while
# local runs on the lock stayed green (Core #1653, 2026-12-06), and nothing showed the version change.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
failures=0

cat >"$scratch/locked.json" <<'JSON'
{"packages":[{"name":"filament/actions","version":"v5.12.4"},{"name":"laravel/framework","version":"v13.1.0"},{"name":"old/package","version":"2.0.0"}],"packages-dev":[{"name":"pestphp/pest","version":"v4.1.0"}]}
JSON
cat >"$scratch/updated.json" <<'JSON'
{"packages":[{"name":"filament/actions","version":"v5.12.5"},{"name":"laravel/framework","version":"v13.1.0"},{"name":"new/package","version":"1.0.0"}],"packages-dev":[{"name":"pestphp/pest","version":"v4.1.0"}]}
JSON

output="$(bash "$root/scripts/latest-dependencies-check.sh" --diff-locks "$scratch/locked.json" "$scratch/updated.json")"
expect() {
    if grep -qxF -- "$2" <<<"$output"; then echo "ok   $1"; else echo "FAIL $1 (missing: $2)"; echo "$output" | sed 's/^/     /'; failures=$((failures + 1)); fi
}
expect 'names a package whose version moved' 'filament/actions v5.12.4 -> v5.12.5'
expect 'names a package the update added' 'new/package (new) -> 1.0.0'
expect 'names a package the update removed' 'old/package 2.0.0 -> (removed)'
if grep -qF 'laravel/framework' <<<"$output" || grep -qF 'pestphp/pest' <<<"$output"; then
    echo 'FAIL listed a package that did not move'; failures=$((failures + 1))
else
    echo 'ok   leaves unchanged packages out'
fi

if bash "$root/scripts/latest-dependencies-check.sh" --diff-locks "$scratch/locked.json" >/dev/null 2>&1; then
    echo 'FAIL accepted --diff-locks with one file'; failures=$((failures + 1))
else
    echo 'ok   refuses --diff-locks without both files'
fi

# A branch with no changed tests must not report a pass: nothing ran (exit 3). A missing origin/main is
# a setup failure (exit 2), not a pass either.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_AUTHOR_NAME=T GIT_AUTHOR_EMAIL=t@example.test GIT_COMMITTER_NAME=T GIT_COMMITTER_EMAIL=t@example.test
repo="$scratch/repo"
git init -q --initial-branch=main "$repo"
git -C "$repo" commit -q --allow-empty -m base
status=0; (cd "$repo" && bash "$root/scripts/latest-dependencies-check.sh") >/dev/null 2>&1 || status=$?
if [[ "$status" == 2 ]]; then echo 'ok   a missing origin/main is a setup failure'; else echo "FAIL missing origin/main exited $status, want 2"; failures=$((failures + 1)); fi
git -C "$repo" update-ref refs/remotes/origin/main HEAD
status=0; (cd "$repo" && bash "$root/scripts/latest-dependencies-check.sh") >/dev/null 2>&1 || status=$?
if [[ "$status" == 3 ]]; then echo 'ok   nothing to run is not a pass'; else echo "FAIL nothing to run exited $status, want 3"; failures=$((failures + 1)); fi

exit $((failures > 0))
