#!/usr/bin/env bash
# scripts/cancel-orphan-merge-queue-runs.sh cancels only runs whose merge group is gone, with stubbed gh and git.
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d "${TMPDIR:-/tmp}/mq-orphans.XXXXXX")"
trap 'rm -rf "$scratch"' EXIT
mkdir -p "$scratch/bin"

# The queue holds #1748 and #1744. Runs:
#   900 this run (its group is gone, but a run never cancels itself)
#   901 #1311: a stale branch still exists, but the PR left the queue long ago -> cancel; stays queued -> force-cancel
#   902 #1748: in the queue and its branch exists -> keep
#   903 #1750: left the queue and its branch is gone -> cancel; completes after cancel -> no force-cancel
#   904 #1744: in the queue, but this older group's branch is gone (re-queued) -> cancel
cat > "$scratch/bin/gh" <<'STUB'
#!/usr/bin/env bash
log="$STUB_DIR/calls"
case "$*" in
    *graphql*)
        [ -e "$STUB_DIR/graphql-fails" ] && exit 1
        touch "$STUB_DIR/queue-read"
        if [ -e "$STUB_DIR/queue-big" ]; then printf '101\n1748\n'; else printf '2\n1748\n1744\n'; fi ;;
    *"status=waiting"*)
        # #1760 joins the queue (and starts run 905) only after the queue was read.
        if [ -e "$STUB_DIR/queue-read" ]; then printf '905 gh-readonly-queue/main/pr-1760-new\n'; fi ;;
    *"status=queued"*) printf '900 gh-readonly-queue/main/pr-1750-aaa\n901 gh-readonly-queue/main/pr-1311-bbb\n' ;;
    *"status=in_progress"*) printf '902 gh-readonly-queue/main/pr-1748-ccc\n903 gh-readonly-queue/main/pr-1750-ddd\n904 gh-readonly-queue/main/pr-1744-old\n901 gh-readonly-queue/main/pr-1311-bbb\n' ;;
    *"status="*) ;;
    *"-X POST"*) echo "$*" >> "$log" ;;
    *"runs/901"*) echo queued ;;
    *"runs/"*) echo completed ;;
    *) echo "unexpected gh $*" >&2; exit 9 ;;
esac
STUB
cat > "$scratch/bin/git" <<'STUB'
#!/usr/bin/env bash
[ "$1" = ls-remote ] || exit 9
case "$*" in
    *pr-1748-ccc*|*pr-1311-bbb*) exit 0 ;;
    *) exit 2 ;;
esac
STUB
chmod +x "$scratch/bin/gh" "$scratch/bin/git"

run() {
    STUB_DIR="$scratch" PATH="$scratch/bin:$PATH" GITHUB_REPOSITORY=capell-app/capell GITHUB_RUN_ID=900 CANCEL_SETTLE_SECONDS=0 \
        bash "$root/scripts/cancel-orphan-merge-queue-runs.sh"
}

output="$(run)"
calls="$(cat "$scratch/calls")"
expected="api -X POST repos/capell-app/capell/actions/runs/901/cancel
api -X POST repos/capell-app/capell/actions/runs/901/force-cancel
api -X POST repos/capell-app/capell/actions/runs/903/cancel
api -X POST repos/capell-app/capell/actions/runs/904/cancel"
[ "$calls" = "$expected" ] || { printf 'FAIL: unexpected cancels:\n%s\n--- output\n%s\n' "$calls" "$output" >&2; exit 1; }
grep -q 'cancelled: 3; live runs kept: 1' <<<"$output" || { echo "FAIL: summary: $output" >&2; exit 1; }
echo 'PASS: dead and stale groups are cancelled (force-cancel when still queued); the live group and this run are kept'

rm -f "$scratch/calls"
touch "$scratch/graphql-fails"
output="$(run)"
[ ! -e "$scratch/calls" ] || { echo "FAIL: cancelled runs without reading the queue: $(cat "$scratch/calls")" >&2; exit 1; }
grep -q 'Could not read the merge queue' <<<"$output" || { echo "FAIL: no warning: $output" >&2; exit 1; }
echo 'PASS: nothing is cancelled when the merge queue cannot be read'

rm -f "$scratch/calls" "$scratch/graphql-fails" "$scratch/queue-read"
touch "$scratch/queue-big"
output="$(run)"
[ ! -e "$scratch/calls" ] || { echo "FAIL: cancelled runs although the queue is longer than one page: $(cat "$scratch/calls")" >&2; exit 1; }
grep -q 'more than one page' <<<"$output" || { echo "FAIL: no warning: $output" >&2; exit 1; }
echo 'PASS: nothing is cancelled when the merge queue is longer than one page'
