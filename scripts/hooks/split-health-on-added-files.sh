#!/usr/bin/env bash
# Pre-commit: when the commit adds a file, check the split repository health files (scripts/sync-split-repository-health.php
# --check). A new docs page needs an export-ignore line in .gitattributes, and a missing one otherwise first failed
# PHP Quality and a Fast PR shard in the hosted queue (2026-12-08, #1690). About two seconds, so commits that add no
# file skip it. Renames and copies count as adding: the new path needs its own export-ignore line.
set -euo pipefail
added="$(git diff --cached --diff-filter=ACR --name-only)"
[ -n "$added" ] || exit 0
if ! php scripts/sync-split-repository-health.php --check; then
    echo "This commit adds files ($(head -n 3 <<<"$added" | paste -sd' ' -)). Run php scripts/sync-split-repository-health.php and stage what it changes." >&2
    exit 1
fi
