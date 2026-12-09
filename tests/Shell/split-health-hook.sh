#!/usr/bin/env bash
# The split-repository-health pre-commit hook refuses a commit that adds a docs page without its export-ignore line,
# which hosted PHP Quality would otherwise first refuse in the queue (2026-12-08: #1690), passes once the health files
# are regenerated, and skips commits that add no file. It runs the real hook from this checkout's
# .pre-commit-config.yaml over a fixture repository holding this checkout's tracked files.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch" 2>/dev/null || { sleep 1; rm -rf "$scratch"; }' EXIT
export GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.test GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.test
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
repo="$scratch/repo"
mkdir -p "$repo"
(cd "$root" && git ls-files -z | rsync -a --from0 --files-from=- ./ "$repo/")
# The hook and its configuration under test come from the working tree, committed or not.
mkdir -p "$repo/scripts/hooks"
cp "$root/scripts/hooks/split-health-on-added-files.sh" "$repo/scripts/hooks/" 2>/dev/null || true
cp "$root/.pre-commit-config.yaml" "$repo/"
git -C "$repo" init -q -b main
git -C "$repo" config gc.auto 0
git -C "$repo" config maintenance.auto false
git -C "$repo" add -A
git -C "$repo" commit -qm base --no-verify

fail() { printf 'FAIL: %s\n%s\n' "$1" "${output:-}" >&2; exit 1; }
hook() { output="$(cd "$repo" && pre-commit run split-repository-health 2>&1)"; }

hook || fail 'the hook refused a commit that adds nothing'

printf '# Probe\n\nA new operations page.\n' >"$repo/docs/operations/split-health-probe.md"
git -C "$repo" add docs/operations/split-health-probe.md
if hook; then fail 'a staged new docs page without its export-ignore line was not refused'; fi
[[ "$output" == *'.gitattributes'*'sync-split-repository-health.php'* ]] || fail 'the refusal did not name .gitattributes and the sync command'

(cd "$repo" && php scripts/sync-split-repository-health.php >/dev/null)
grep -q '^/docs/operations/split-health-probe.md export-ignore$' "$repo/.gitattributes" || fail 'the sync did not add the export-ignore line'
git -C "$repo" add .gitattributes
hook || fail 'the hook refused once the health files were regenerated'

git -C "$repo" commit -qm probe --no-verify
printf '\nEdited.\n' >>"$repo/docs/operations/split-health-probe.md"
git -C "$repo" add docs/operations/split-health-probe.md
hook || fail 'the hook refused a commit that only edits a file'

git -C "$repo" commit -qm edit --no-verify
git -C "$repo" mv docs/operations/split-health-probe.md docs/operations/split-health-renamed.md
if hook; then fail 'a staged rename of a docs page without the new export-ignore line was not refused'; fi
(cd "$repo" && php scripts/sync-split-repository-health.php >/dev/null)
grep -q '^/docs/operations/split-health-renamed.md export-ignore$' "$repo/.gitattributes" || fail 'the sync did not add the renamed page'
git -C "$repo" add .gitattributes
hook || fail 'the hook refused a rename once the health files were regenerated'
echo 'split repository health hook: OK'
