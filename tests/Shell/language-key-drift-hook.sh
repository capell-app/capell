#!/usr/bin/env bash
# The language-key-drift pre-commit hook refuses a staged translation key built at runtime, which CI's
# check:lang-keys would otherwise first refuse after the push (2026-12-08: #1697, #1713, #1710), and passes once
# the key is static. It runs the real hook from this checkout's .pre-commit-config.yaml over a fixture repository
# holding the packages, the drift script, its audit and its baseline.
# shellcheck disable=SC2016 # the PHP written into the fixture is literal
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d)"
# A git process still finishing in the fixture (background auto-maintenance) can make the first removal fail with
# "Directory not empty", which turned a passing run into exit 1; retry once.
trap 'rm -rf "$scratch" 2>/dev/null || { sleep 1; rm -rf "$scratch"; }' EXIT
export GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.test GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.test
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
repo="$scratch/repo"
mkdir -p "$repo"
# Tracked files only (git archive would honour export-ignore, which drops scripts/).
(cd "$root" && git ls-files -z packages scripts/audit-language-keys.sh scripts/language-keys-baseline.json \
    | rsync -a --from0 --files-from=- ./ "$repo/")
cp "$root/scripts/check-language-key-drift.php" "$repo/scripts/"
cp "$root/.pre-commit-config.yaml" "$repo/"
git -C "$repo" init -q -b main
git -C "$repo" config gc.auto 0
git -C "$repo" config maintenance.auto false
git -C "$repo" add -A
git -C "$repo" commit -qm base --no-verify

fail() { printf 'FAIL: %s\n%s\n' "$1" "${output:-}" >&2; exit 1; }
hook() { output="$(cd "$repo" && pre-commit run language-key-drift 2>&1)"; }
target="$repo/packages/admin/src/Actions/ActivateLockdownAction.php"
original="$(cat "$target")"

hook || fail 'the hook refused an unchanged fixture'

printf '%s\n\nfunction capell_lang_probe(string $v): string { return __(%s . $v); }\n' "$original" "'capell-admin::message.'" > "$target"
git -C "$repo" add "$target"
if hook; then fail 'a staged translation key built at runtime was not refused'; fi
[[ "$output" == *'New dynamic translation sites'*'capell-admin::message.*'* ]] || fail 'the refusal did not name the dynamic key family'

printf '%s\n\nfunction capell_lang_probe(): string { return __(%s); }\n' "$original" "'capell-admin::message.lockdown_invalid_provider'" > "$target"
git -C "$repo" add "$target"
hook || fail 'a static key that exists was refused'
echo 'language-key drift hook: OK'
