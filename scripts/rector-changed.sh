#!/usr/bin/env bash

set -euo pipefail

MODE="committed"
RECTOR_ARGS=()

while [[ $# -gt 0 ]]; do
  case "$1" in
    --staged)
      MODE="staged"
      ;;
    *)
      RECTOR_ARGS+=("$1")
      ;;
  esac

  shift
done

CHANGED_FILES=()

if [[ "$MODE" == "staged" ]]; then
  while IFS= read -r file; do
    CHANGED_FILES+=("$file")
  done < <(git diff --cached --name-only --diff-filter=ACMRTUXB)
elif [[ -n "${GITHUB_BASE_REF:-}" ]]; then
  # Only GitHub's own checkout of a pull request has the base branch as its first parent. A branch
  # that merged the base branch in has its own work there.
  if [[ "${GITHUB_REF:-}" == refs/pull/*/merge ]] && git rev-parse --verify --quiet HEAD^2 >/dev/null; then
    BASE_COMMIT="$(git rev-parse HEAD^1)"
  else
    git fetch --no-tags origin "$GITHUB_BASE_REF"

    BASE_COMMIT="$(git merge-base "origin/$GITHUB_BASE_REF" HEAD)"
  fi

  while IFS= read -r file; do
    CHANGED_FILES+=("$file")
  done < <(git diff --name-only --diff-filter=ACMRTUXB "$BASE_COMMIT"...HEAD)
else
  # A local run checks what the next commit could hold: tracked changes, plus new files not yet added.
  while IFS= read -r file; do
    CHANGED_FILES+=("$file")
  done < <(git diff --name-only --diff-filter=ACMRTUXB HEAD; git ls-files --others --exclude-standard)
fi

PHP_FILES=()

if [[ ${#CHANGED_FILES[@]} -gt 0 ]]; then
  for file in "${CHANGED_FILES[@]}"; do
    if [[ -f $file && $file == *.php ]]; then
      PHP_FILES+=("$file")
    fi
  done
fi

if [[ ${#PHP_FILES[@]} -eq 0 ]]; then
  echo "No changed PHP files for Rector."
  exit 0
fi

PHP_BINARY="${PHP_BINARY:-php}"
BATCH_SIZE="${RECTOR_CHANGED_BATCH_SIZE:-50}"

echo "Running Rector on ${#PHP_FILES[@]} changed PHP file(s)..."
for ((offset = 0; offset < ${#PHP_FILES[@]}; offset += BATCH_SIZE)); do
  batch=("${PHP_FILES[@]:offset:BATCH_SIZE}")
  command=("$PHP_BINARY" vendor/bin/rector --no-progress-bar)

  if [[ ${#RECTOR_ARGS[@]} -gt 0 ]]; then
    command+=("${RECTOR_ARGS[@]}")
  fi

  command+=("${batch[@]}")

  XDEBUG_MODE=off "${command[@]}"
done
