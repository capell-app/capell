#!/usr/bin/env bash
# The fast check:* scripts of the required PHP Quality (8.4) job, before a push. #1830 and #1835 (2026-12-11) passed
# every local hook, then failed that job on one of these (once check:test-weak-assertions). Each takes about a second
# and reads the whole tree (none takes a file list, and the weak-assertion check takes only one test root), so all run
# on every branch push: about 15 s together. Turbo runs them before the push (the hook id names no test).
# The sibling floor check needs release tags, which the push snapshot lacks, so it stays hosted only.
# tests/Shell/test_php_quality_local_parity.py fails when the job gains a check that no hook runs.
set -u
cd "$(git rev-parse --show-toplevel)"

# Only a branch push to this repository's own origin carries code to check; release tooling pushes
# split commits and tags elsewhere.
normalise() { printf '%s\n' "$1" | sed -e 's#^git@github.com:#https://github.com/#' -e 's#\.git$##' -e 's#/$##'; }
if [ "$(normalise "${PRE_COMMIT_REMOTE_URL:-$(git remote get-url origin)}")" != "$(normalise "$(git remote get-url origin)")" ]; then
    exit 0
fi
case "${PRE_COMMIT_REMOTE_BRANCH:-refs/heads/}" in
    refs/heads/*) ;;
    *) exit 0 ;;
esac

checks=(
    'php scripts/check-composer-major-constraints.php'
    'php scripts/sync-split-repository-health.php --check'
    'php scripts/check-root-docs.php'
    'php scripts/check-readme-engineering-standards.php'
    'php scripts/check-docs-links.php'
    'php scripts/check-docs-orphans.php'
    'php scripts/check-docs-requirements.php'
    'php scripts/check-docs-artisan-commands.php'
    'php scripts/check-docs-env-vars.php'
    'php scripts/check-docs-config-keys.php'
    'php scripts/check-agent-schema-contract.php'
    'php scripts/check-package-dependencies.php'
    'php scripts/check-queue-contract.php'
    'php scripts/check-test-weak-assertions.php'
    'php scripts/check-lang-spelling.php'
)

# The finished styles need Filament and Tailwind as locked; a checkout without them leaves this to the hosted job.
if [ -d vendor/filament/filament ] && [ -x node_modules/.bin/tailwindcss ]; then
    checks+=('node scripts/build-finished-styles.mjs --check')
fi

failed=()
for check in "${checks[@]}"; do
    if ! output="$($check 2>&1)"; then
        printf '%s failed:\n%s\n\n' "$check" "$(printf '%s\n' "$output" | tail -n 20)" >&2
        failed+=("$check")
    fi
done

if [ "${#failed[@]}" -gt 0 ]; then
    printf 'Refused push: %d PHP Quality check(s) failed: %s\n' "${#failed[@]}" "$(IFS=,; echo "${failed[*]}")" >&2
    exit 1
fi
