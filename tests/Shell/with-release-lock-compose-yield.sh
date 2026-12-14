#!/usr/bin/env bash
# `./capell` runs every full-scope test command through `with-release-lock.py --compose`. A release that announces it
# is waiting for the gate must end that run too: the container command is cancelled through its owner record and the
# guardian exits 75. A Compose stand-in runs the container helper on the host.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d)"
cleanup() {
    kill -- $(jobs -p) 2> /dev/null || true
    [ -s "$scratch/pid" ] && kill -9 "$(cat "$scratch/pid")" 2> /dev/null || true
    rm -rf "$scratch"
}
trap cleanup EXIT
export TMPDIR="$scratch"
export CAPELL_RELEASE_VERIFICATION_LOCK_PATH="$scratch/gate.lock"
unset CAPELL_NO_RELEASE_LOCK CAPELL_RELEASE_GATE_HELD CAPELL_RELEASE_VERIFICATION_OWNER HEAVY_SLOT_OWNER || true
fail() { echo "FAIL: $1" >&2; exit 1; }

# Stand-in for `docker compose exec [options] service python3 <helper> --container ...`. Like Docker, killing the
# client does not reach the process in the container: the helper runs in its own session and stops only when the
# guardian cancels it through its owner record, so the test fails if that cancellation is not delivered.
cat > "$scratch/compose" <<'STUB'
#!/usr/bin/env bash
shift # exec
while [ "$1" != python3 ]; do shift; done
shift 2 # python3 and the in-container helper path
exec python3 -c '
import os, signal, sys
child = os.fork()
if child == 0:
    os.setsid()
    os.execv(sys.executable, [sys.executable, os.environ["CAPELL_TEST_HELPER"], *sys.argv[1:]])
signal.signal(signal.SIGTERM, signal.SIG_DFL)
_, status = os.waitpid(child, 0)
raise SystemExit(os.waitstatus_to_exitcode(status))
' "$@"
STUB
chmod +x "$scratch/compose"
export CAPELL_TEST_HELPER="$root/scripts/testing/with-release-lock.py"

# shellcheck disable=SC2016 # the inner shell expands $$.
python3 "$root/scripts/testing/with-release-lock.py" --compose "$scratch/compose" -- web bash -c 'echo $$ > "$0/pid"; exec sleep 120' "$scratch" &
guardian=$!
for _ in $(seq 100); do [ -s "$scratch/pid" ] && break; sleep .1; done
[ -s "$scratch/pid" ] || fail 'the container command never started'
sleep 2
kill -0 "$guardian" 2> /dev/null || fail 'the guardian ended with no release waiting'

printf '{"schema": 1, "pid": %d, "deadline": %d}' "$$" "$(( $(date +%s) + 3600 ))" > "$CAPELL_RELEASE_VERIFICATION_LOCK_PATH.writer-waiting"
status=0
for _ in $(seq 200); do kill -0 "$guardian" 2> /dev/null || break; sleep .2; done
kill -0 "$guardian" 2> /dev/null && fail 'the guardian kept the gate while a release was waiting for it'
wait "$guardian" || status=$?
[ "$status" = 75 ] || fail "the guardian exited $status instead of yielding with 75"
kill -0 "$(cat "$scratch/pid")" 2> /dev/null && fail 'the container command was left running after the guardian yielded'
echo 'with-release-lock-compose-yield: ok'
