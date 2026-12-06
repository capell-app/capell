#!/usr/bin/env bash
# scripts/latest-dependencies-check.sh must name every package the merge queue's `composer update`
# moves away from the lock. Bug caught: Filament 5.12.4 -> 5.12.5 failed the queue for every PR while
# local runs on the lock stayed green (Core #1653, 2026-12-06), and nothing showed the version change.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
failures=0

cat >"$scratch/locked.json" <<'JSON'
{"packages":[{"name":"filament/actions","version":"v5.12.4"},{"name":"laravel/framework","version":"v13.1.0"}],"packages-dev":[{"name":"pestphp/pest","version":"v4.1.0"}]}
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

exit $((failures > 0))
