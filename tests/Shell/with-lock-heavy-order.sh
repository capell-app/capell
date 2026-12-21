#!/usr/bin/env bash
# A static lock and a heavy slot must always be taken in one order: slot first, then lock.
# On 10 December a Core run took the host-wide capell-static lock and then queued for a heavy
# slot, while hooks that already held slots waited for that lock: neither side could move.
# This replays it with a one-slot fake guard. Job B holds the slot and then asks for the lock;
# job A asks for the lock and its slot (the with-lock.php order under test) meanwhile.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d)"
# Each job runs in its own process group, so a deadlocked pair is ended whole on exit. Loops avoid
# command substitution, which job control would warn about.
set -m
cleanup() {
    local job
    for job in $(jobs -p); do kill -- "-$job" 2> /dev/null || true; done
    wait 2> /dev/null
    rm -rf "$scratch"
}
trap cleanup EXIT
export TMPDIR="$scratch/tmp"
mkdir -p "$TMPDIR" "$scratch/checkout/scripts"
cp "$root/scripts/with-lock.php" "$root/scripts/heavy-admission.php" "$scratch/checkout/scripts/"
fail() { echo "FAIL: $1" >&2; exit 1; }

# One slot. A nested run inherits it through HEAVY_SLOT_OWNER, like the real guard. A waiter
# announces itself before blocking, so the test knows job A has reached the queue.
cat > "$scratch/guard" <<'GUARD'
#!/usr/bin/env python3
import fcntl, os, subprocess, sys
command = sys.argv[4:]
if os.environ.get('HEAVY_SLOT_OWNER'):
    os.execvp(command[0], command)
slot = os.environ['FAKE_SLOT']
open(f'{slot}.waiting-{os.getpid()}', 'w').close()
with open(slot, 'w') as handle:
    fcntl.flock(handle, fcntl.LOCK_EX)
    os.unlink(f'{slot}.waiting-{os.getpid()}')
    raise SystemExit(subprocess.call(command, env=dict(os.environ, HEAVY_SLOT_OWNER='{"fake": true}')))
GUARD
chmod +x "$scratch/guard"
export HEAVY_SLOT_GUARD="$scratch/guard" FAKE_SLOT="$scratch/slot"
unset HEAVY_SLOT_OWNER CAPELL_HEAVY_ADMITTED CAPELL_NO_LOCK HEAVY_SLOT_ENABLED HEAVY_LANE CAPELL_HEAVY_LABEL CAPELL_HEAVY_WEIGHT || true

cd "$scratch/checkout"
# Job B: a hook from another repository (slot, then the host-wide capell-static lock, which every
# repository's with-lock.php shares in $TMPDIR/capell-locks). It takes that lock file directly, so
# the test proves with-lock.php's own order, not its lock scoping. It waits for job A to hold the
# lock or queue for the slot.
mkdir -p "$TMPDIR/capell-locks"
# shellcheck disable=SC2016 # $0 belongs to the inner bash.
"$scratch/guard" --weight 2 capell-static-staged bash -c '
    touch "$0/b-has-slot"
    for _ in $(seq 600); do
        compgen -G "$FAKE_SLOT.waiting-*" > /dev/null && break
        sleep .05
    done
    php -r '"'"'$h = fopen($argv[1], "c+"); flock($h, LOCK_EX); touch($argv[2]);'"'"' \
        "$TMPDIR/capell-locks/capell-static.lock" "$0/b-ran"' "$scratch" &
for ((n = 0; n < 600; n++)); do [ -f "$scratch/b-has-slot" ] && break; sleep .05; done
[ -f "$scratch/b-has-slot" ] || fail 'job B never took the slot'
# Job A: with-lock.php run directly, outside any admission.
php scripts/with-lock.php capell-static -- touch "$scratch/a-ran" &

# Hang ceiling only: once B holds its slot both jobs finish in well under a second.
for ((n = 0; n < 600; n++)); do [ -f "$scratch/a-ran" ] && [ -f "$scratch/b-ran" ] && break; sleep .05; done
[ -f "$scratch/b-ran" ] || fail 'job B, holding the slot, is stuck behind the static lock job A holds while it queues for that slot'
[ -f "$scratch/a-ran" ] || fail 'job A never ran after job B released the slot'
wait

# PHPStan never runs twice on one host: admitted runs in two checkouts, each already holding its slots,
# take turns on a lock beside the slots. Its holder never queues, so nobody can deadlock on it.
for checkout in one two; do
    mkdir -p "$scratch/$checkout/scripts"
    cp "$root/scripts/with-lock.php" "$root/scripts/heavy-admission.php" "$scratch/$checkout/scripts/"
done
mkdir -p "$scratch/pool"
owner="{\"root\": \"$scratch/pool\"}"
# As in an admitted re-run: with-lock.php must not queue again, or a timed-out attempt leaves a child behind.
export CAPELL_HEAVY_ADMITTED=1
rm -f "$scratch/held" "$scratch/release"
# shellcheck disable=SC2016 # $0 and $1 belong to the inner bash.
(cd "$scratch/one" && HEAVY_SLOT_OWNER="$owner" php scripts/with-lock.php capell-static -- \
    bash -c 'touch "$0"; while [ ! -f "$1" ]; do sleep .05; done' "$scratch/held" "$scratch/release") &
for ((n = 0; n < 600; n++)); do [ -f "$scratch/held" ] && break; sleep .05; done
[ -f "$scratch/held" ] || fail 'the first admitted PHPStan never started'
set +m
second="$(cd "$scratch/two" && HEAVY_SLOT_OWNER="$owner" perl -e 'alarm shift; exec @ARGV' 2 \
    php scripts/with-lock.php capell-static -- echo ran 2> /dev/null || true)"
staged="$(cd "$scratch/two" && HEAVY_LANE=light HEAVY_SLOT_OWNER="$owner" perl -e 'alarm shift; exec @ARGV' 10 \
    php scripts/with-lock.php capell-static -- echo ran 2> /dev/null || true)"
other="$(cd "$scratch/two" && HEAVY_SLOT_OWNER="$owner" perl -e 'alarm shift; exec @ARGV' 10 \
    php scripts/with-lock.php capell-other -- echo ran 2> /dev/null || true)"
set -m
[ "$second" != ran ] || fail 'two admitted PHPStan runs in different checkouts ran at once'
[ "$staged" = ran ] || fail 'a commit hook waited for another checkout PHPStan'
[ "$other" = ran ] || fail 'a stage other than static analysis waited for PHPStan'
touch "$scratch/release"
wait
second="$(cd "$scratch/two" && HEAVY_SLOT_OWNER="$owner" php scripts/with-lock.php capell-static -- echo ran)"
[ "$second" = ran ] || fail 'PHPStan stayed blocked after the running one ended'
echo 'PROOF: an admitted run never waits on a lock whose holder queues for a slot, and PHPStan runs once per host'
