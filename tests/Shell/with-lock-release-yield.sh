#!/usr/bin/env bash
# A pull request's tests receipt holds the release gate shared for over an hour. A release that announces it is
# waiting for the exclusive gate must not queue behind it: the holder ends with exit 75 and its whole process tree
# stops. A holder that the release itself started (CAPELL_RELEASE_GATE_HELD) must keep running, because the writer
# waits on that holder.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d)"
trap 'kill -- $(jobs -p) 2> /dev/null || true; rm -rf "$scratch"' EXIT
export TMPDIR="$scratch"
export CAPELL_RELEASE_VERIFICATION_LOCK_PATH="$scratch/gate.lock"
export CAPELL_RELEASE_YIELD_POLL_SECONDS=1
# Core queues gate holders in the host heavy pool; this test must not wait in it.
export HEAVY_SLOT_ENABLED=0
unset CAPELL_NO_RELEASE_LOCK CAPELL_RELEASE_GATE_HELD CAPELL_RELEASE_VERIFICATION_OWNER HEAVY_SLOT_OWNER || true
fail() { echo "FAIL: $1" >&2; exit 1; }

announce() { # <pid of a live process>
    printf '{"schema": 1, "pid": %d, "deadline": %d}' "$1" "$(( $(date +%s) + 3600 ))" > "$CAPELL_RELEASE_VERIFICATION_LOCK_PATH.writer-waiting"
}

# A holder whose command starts a grandchild, as the Pest shards do.
# shellcheck disable=SC2016 # the inner shell expands $$.
holder() { php "$root/scripts/with-lock.php" capell-release-verification -- bash -c 'sleep 120 & echo $! > "$0/grandchild"; wait' "$scratch"; }

holder & holder_pid=$!
for _ in $(seq 100); do [ -s "$scratch/grandchild" ] && break; sleep .1; done
[ -s "$scratch/grandchild" ] || fail 'the holder never started its command'
grandchild=$(cat "$scratch/grandchild")

# No writer: the holder keeps running.
sleep 2
kill -0 "$holder_pid" 2> /dev/null || fail 'the holder ended with no release waiting'

announce "$$"
status=0
for _ in $(seq 150); do kill -0 "$holder_pid" 2> /dev/null || break; sleep .2; done
kill -0 "$holder_pid" 2> /dev/null && fail 'the holder kept the gate while a release was waiting for it'
wait "$holder_pid" || status=$?
[ "$status" = 75 ] || fail "the holder exited $status instead of yielding with 75 to a waiting release"
kill -0 "$grandchild" 2> /dev/null && fail 'the holder left its command running after it yielded'

# The release's own lanes (they inherit the held marker) never yield to the writer waiting on them.
rm -f "$scratch/grandchild"
CAPELL_RELEASE_GATE_HELD=1 php "$root/scripts/with-lock.php" capell-release-verification -- bash -c 'sleep 3' &
lane=$!
sleep 2.5
kill -0 "$lane" 2> /dev/null || fail 'a lane started by the release yielded to the writer waiting on it'
wait "$lane" || fail 'a lane started by the release failed'
echo 'with-lock-release-yield: ok'
