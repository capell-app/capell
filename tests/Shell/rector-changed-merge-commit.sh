#!/usr/bin/env bash
# rector-changed.sh must check the branch's own files when the branch's last commit merges the
# base branch in. It took the first parent of any merge commit as the base, which is right for the
# checkout GitHub makes for a pull request and wrong here: only the files of the base branch were
# checked, and the branch's own passed unread.
#
# A fake php records the files Rector is given.
# SCRIPT_UNDER_TEST overrides the script path (to prove the test fails without the fix).
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
script="${SCRIPT_UNDER_TEST:-$root/scripts/rector-changed.sh}"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
export GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.test
export GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.test
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1

origin="$scratch/origin.git"
repo="$scratch/repo"
git init -q --bare --initial-branch=main "$origin"
git clone -q "file://$origin" "$repo" 2> /dev/null
git -C "$repo" config core.hooksPath /dev/null

commit_file() {
  mkdir -p "$repo/$(dirname "$1")"
  printf '<?php\n' > "$repo/$1"
  git -C "$repo" add "$1"
  git -C "$repo" commit -qm "$1"
}

mkdir -p "$repo/scripts"
cp "$script" "$repo/scripts/rector-changed.sh"
git -C "$repo" add scripts
git -C "$repo" commit -qm base
git -C "$repo" branch -M main
git -C "$repo" checkout -q -b feature
commit_file src/Branch.php
git -C "$repo" checkout -q main
commit_file src/Main.php
git -C "$repo" push -q origin main

bin="$scratch/bin"
mkdir -p "$bin"
cat > "$bin/php" <<'FAKE'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$RECORD"
FAKE
chmod +x "$bin/php"

expect_only_the_branch() {
  local name="$1" ref="$2" record="$scratch/record"
  rm -f "$record"
  touch "$record"
  if ! (cd "$repo" && env PHP_BINARY="$bin/php" RECORD="$record" GITHUB_BASE_REF=main GITHUB_REF="$ref" \
    bash scripts/rector-changed.sh > "$scratch/out" 2>&1); then
    echo "FAIL: $name: rector-changed.sh exited non-zero" >&2
    cat "$scratch/out" >&2
    exit 1
  fi
  if ! grep -q 'src/Branch.php' "$record" || grep -q 'src/Main.php' "$record"; then
    echo "FAIL: $name: expected src/Branch.php alone, Rector was given:" >&2
    cat "$record" "$scratch/out" >&2
    exit 1
  fi
}

# GitHub's checkout for a pull request: the branch merged into the base branch.
git -C "$repo" checkout -q --detach main
git -C "$repo" merge -q --no-ff -m pull feature
expect_only_the_branch "pull request checkout" refs/pull/1/merge

# A branch whose last commit merges the base branch in.
git -C "$repo" checkout -q feature
git -C "$repo" merge -q --no-ff -m update main
expect_only_the_branch "branch with main merged in" ""
echo "PASS"
