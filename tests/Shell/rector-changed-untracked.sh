#!/usr/bin/env bash
# A local `composer rector:check` must cover a new PHP file that has not been added to git yet.
# It used to list only `git diff HEAD`, so an untracked file needing a rewrite passed the check
# and was first rewritten by the pre-commit hook.
#
# This runs the real Rector with the repository's rector.php on a scratch repository whose only
# change is an untracked file Rector rewrites, and expects the dry run to fail.
# SCRIPT_UNDER_TEST overrides the script path (to prove the test fails without the fix).
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
script="${SCRIPT_UNDER_TEST:-$root/scripts/rector-changed.sh}"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
export GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.test
export GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.test
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1

repo="$scratch/repo"
mkdir -p "$repo/scripts" "$repo/packages/demo/src"
git init -q --initial-branch=main "$repo"
cp "$script" "$repo/scripts/rector-changed.sh"
ln -s "$root/rector.php" "$repo/rector.php"
ln -s "$root/composer.json" "$repo/composer.json"
ln -s "$root/vendor" "$repo/vendor"
printf 'vendor\n' > "$repo/.gitignore"
git -C "$repo" add scripts/rector-changed.sh rector.php composer.json .gitignore
git -C "$repo" -c core.hooksPath= commit -qm base

# Untracked, and missing the arrow function return type Rector adds.
cat > "$repo/packages/demo/src/Untracked.php" <<'PHP'
<?php

declare(strict_types=1);

$double = static fn (int $value) => $value * 2;
PHP

if (cd "$repo" && env -u GITHUB_BASE_REF bash scripts/rector-changed.sh --dry-run > "$scratch/out" 2>&1); then
  echo "FAIL: rector:check passed with an untracked file Rector rewrites" >&2
  cat "$scratch/out" >&2
  exit 1
fi
if ! grep -q 'packages/demo/src/Untracked.php' "$scratch/out"; then
  echo "FAIL: rector:check failed without naming the untracked file" >&2
  cat "$scratch/out" >&2
  exit 1
fi
echo "PASS"
