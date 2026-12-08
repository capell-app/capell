#!/usr/bin/env bash
# Architecture and contract tests before a push. Hosted CI is often billing-blocked, and three Core PRs on
# 2026-12-08 passed their targeted tests and the deferred PHPStan check, then failed hosted CI on one of these
# fast tests (#1677 LaravelActionsTraitContractTest, #1684 CoreNamesNoOptionalPackagesTest, #1685
# SiteAccessQueriesTest). Runs packages/<package>/tests/Arch for every package the pushed commits change
# (every package's when shared test configuration changes) and every tests/Unit/*ContractTest.php.
# About 80 s for all of them on a loaded host, so turbo defers it (its hook id names a test).
set -eu
cd "$(git rev-parse --show-toplevel)"

# Only a branch push to this repository's own origin carries code to test; release tooling pushes
# split commits and tags elsewhere.
normalise() { printf '%s\n' "$1" | sed -e 's#^git@github.com:#https://github.com/#' -e 's#\.git$##' -e 's#/$##'; }
if [ "$(normalise "${PRE_COMMIT_REMOTE_URL:-$(git remote get-url origin)}")" != "$(normalise "$(git remote get-url origin)")" ]; then
    exit 0
fi
case "${PRE_COMMIT_REMOTE_BRANCH:-refs/heads/}" in
    refs/heads/*) ;;
    *) exit 0 ;;
esac
to_ref="${PRE_COMMIT_TO_REF:-HEAD}"
if [ "$(git rev-parse "$to_ref^{commit}")" != "$(git rev-parse HEAD)" ]; then
    echo "Refused push: the pushed commit is not checked out, so its architecture tests cannot run. Check it out and push it from there." >&2
    exit 1
fi

base="${CAPELL_PRE_PUSH_ANALYSIS_BASE:-origin/main}"
git rev-parse --verify --quiet "$base" > /dev/null || {
    echo "pre-push architecture tests: unknown base $base; fetch it or set CAPELL_PRE_PUSH_ANALYSIS_BASE." >&2
    exit 1
}

changed="$(git diff --name-only --no-renames "$base...HEAD")"
[ -n "$changed" ] || exit 0

paths=()
everything=0
# Shared test configuration and dependencies can break any package's rules.
if printf '%s\n' "$changed" | grep -qE '^(composer\.(json|lock)|phpunit\.xml|tests/(Pest|TestCase)\.php|tests/Support/)'; then
    everything=1
fi
for arch in packages/*/tests/Arch; do
    [ -d "$arch" ] || continue
    package="${arch%/tests/Arch}"
    if [ "$everything" = 1 ] || printf '%s\n' "$changed" | grep -q "^$package/"; then
        paths+=("$arch")
    fi
done
for contract in tests/Unit/*ContractTest.php; do
    [ -f "$contract" ] && paths+=("$contract")
done
[ "${#paths[@]}" -gt 0 ] || exit 0

# The default Homebrew PATH selects a newer PHP; Core supports 8.4.
[ -d /opt/homebrew/opt/php@8.4/bin ] && export PATH="/opt/homebrew/opt/php@8.4/bin:$PATH"

# One serial Pest process, so weight 1. Skip the wrap inside an existing reservation; without the
# queue (a CI runner) run unguarded.
heavy_wrap=()
if [ -n "${HEAVY_SLOT_OWNER:-}" ]; then
    :
elif command -v heavy > /dev/null 2>&1; then
    heavy_wrap=(heavy run -w 1 core-pre-push-arch --)
elif [ -x "$HOME/.local/share/heavy/heavy-slot.sh" ]; then
    heavy_wrap=("$HOME/.local/share/heavy/heavy-slot.sh" --weight 1 core-pre-push-arch)
else
    echo "pre-push architecture tests: no heavy queue found (heavy or ~/.local/share/heavy/heavy-slot.sh); running unguarded." >&2
fi
export HEAVY_MAX_WAIT_SECONDS="${HEAVY_MAX_WAIT_SECONDS:-7200}"

echo "pre-push architecture tests: ${#paths[@]} path(s) vs $base: ${paths[*]}"
if ! ${heavy_wrap[@]+"${heavy_wrap[@]}"} php -d max_execution_time=0 -d pcov.enabled=0 vendor/bin/pest --compact --configuration=phpunit.xml "${paths[@]}"; then
    echo "Refused push: an architecture or contract test failed (read the output above). Hosted CI runs the same tests; fix the cause rather than bypassing this hook." >&2
    exit 1
fi
