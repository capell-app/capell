#!/usr/bin/env bash
# Static analysis before a push. Hosted CI is the only other PHPStan gate and is
# often billing-blocked, and the pre-commit hooks only format, so type errors
# otherwise first surface in the release's core.preflight. Analyses the PHP
# files the pushed commits change, with the scoped diff configuration. Callers
# of deleted or renamed files are not re-checked here; the full analysis in
# core.preflight still covers them.
set -eu
cd "$(git rev-parse --show-toplevel)"

# pre-commit supplies the pushed range; PHPStan reads files on disk, so only a
# push of the checked-out commit can be analysed faithfully.
# Release tooling pushes split commits and tags to other repositories; only a
# push to this repository's own origin is a developer push to analyse.
normalise() { printf '%s\n' "$1" | sed -e 's#^git@github.com:#https://github.com/#' -e 's#\.git$##' -e 's#/$##'; }
if [ "$(normalise "${PRE_COMMIT_REMOTE_URL:-$(git remote get-url origin)}")" != "$(normalise "$(git remote get-url origin)")" ]; then
    exit 0
fi

# Only branch pushes carry code to analyse; tags and other refs pass through.
case "${PRE_COMMIT_REMOTE_BRANCH:-refs/heads/}" in
    refs/heads/*) ;;
    *) exit 0 ;;
esac
to_ref="${PRE_COMMIT_TO_REF:-HEAD}"
if [ "$(git rev-parse "$to_ref^{commit}")" != "$(git rev-parse HEAD)" ]; then
    echo "Refused push: the pushed commit is not checked out, so it cannot be analysed. Check it out and push it from there." >&2
    exit 1
fi

base="${CAPELL_PRE_PUSH_ANALYSIS_BASE:-origin/main}"
git rev-parse --verify --quiet "$base" > /dev/null || {
    echo "pre-push analysis: unknown base $base; fetch it or set CAPELL_PRE_PUSH_ANALYSIS_BASE." >&2
    exit 1
}

files=()
while IFS= read -r file; do
    [ -f "$file" ] && files+=("$file")
done < <(git diff --name-only --diff-filter=ACMR "$base...HEAD" | grep -E '^(packages|tests)/.+\.php$|^scripts/benchmark-boot.*\.php$' || true)
if [ "${#files[@]}" -eq 0 ]; then
    exit 0
fi

# PHPStan reads a trait only inside the classes that use it, so those are analysed with it.
changed_count="${#files[@]}"
declares_trait="$(grep -lE '^[[:space:]]*trait[[:space:]]+[A-Za-z_]' -- "${files[@]}" || true)"
listed="$(scripts/guards/with-trait-users.py "${files[@]}")"
files=()
while IFS= read -r file; do files+=("$file"); done <<< "$listed"

# Skip when the pre-commit analysis already passed every commit being pushed. A commit made
# with --no-verify, rebased, amended or cherry-picked has no recorded tree and is analysed here.
# The pre-commit analysis reads only the files of one commit, so a changed trait may never have been read together with
# the classes that use it, also when those are in another commit of this push.
if [ -z "$declares_trait" ] && scripts/guards/analysed-trees.sh covered "$base..HEAD"; then
    echo "pre-push analysis: every commit in $base..HEAD was analysed cleanly at commit; skipping."
    exit 0
fi

dirty="$(git diff --name-only HEAD -- "${files[@]}")"
if [ -n "$dirty" ]; then
    printf 'Refused push: these files have uncommitted edits, so the analysis would not check what is being pushed. Commit or stash them first:\n%s\n' "$dirty" >&2
    exit 1
fi

# The default Homebrew PATH selects PHP 8.5; Core supports 8.4.
[ -d /opt/homebrew/opt/php@8.4/bin ] && export PATH="/opt/homebrew/opt/php@8.4/bin:$PATH"

# PHPStan goes through the host heavy queue. phpstan/diff.neon caps it at four
# workers, which is weight 2, so pushes no longer reserve a full gate and serialise
# behind each other (tests/Shell/pre-push-analysis-heavy.sh keeps the two in step).
# PHPStan cuts the files into jobs of 20 and starts one worker per two jobs, so a
# push of up to 60 changed files runs one worker: weight 1 (almost every push; heavy
# derives the same from the listed files). Skip the wrap when this hook already runs
# inside a heavy reservation. Without the queue (a CI runner, for example) run unguarded.
heavy_weight=2
[ "${#files[@]}" -gt 60 ] || heavy_weight=1
heavy_wrap=()
if [ -n "${HEAVY_SLOT_OWNER:-}" ]; then
    :
elif command -v heavy > /dev/null 2>&1; then
    heavy_wrap=(heavy run -w "$heavy_weight" core-pre-push-analysis --)
elif [ -x "$HOME/.local/share/heavy/heavy-slot.sh" ]; then
    heavy_wrap=("$HOME/.local/share/heavy/heavy-slot.sh" --weight "$heavy_weight" core-pre-push-analysis)
else
    echo "pre-push analysis: no heavy queue found (heavy or ~/.local/share/heavy/heavy-slot.sh); running PHPStan unguarded." >&2
fi
export HEAVY_MAX_WAIT_SECONDS="${HEAVY_MAX_WAIT_SECONDS:-7200}"

echo "pre-push analysis: PHPStan over $changed_count changed file(s) vs $base and $((${#files[@]} - changed_count)) using a changed trait"
if ! ${heavy_wrap[@]+"${heavy_wrap[@]}"} composer analyze:diff -- "${files[@]}"; then
    echo "Refused push: the analysis failed (PHPStan errors, or its runtime could not start; read the output above). Fix the cause; do not bypass this hook." >&2
    exit 1
fi
