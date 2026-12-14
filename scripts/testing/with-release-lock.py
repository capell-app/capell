#!/usr/bin/env python3
"""Hold the host release gate for a checkout-owned container command."""

import fcntl
import json
import math
import os
from pathlib import Path
import re
import signal
import subprocess
import sys
import tempfile
import time
from contextlib import contextmanager

# A run started by a holder of the gate carries this, and never queues behind a waiting writer.
HELD_ENV = 'CAPELL_RELEASE_GATE_HELD'
# No writer announces a deadline more than 24 hours ahead; one further ahead than this never holds test runs back.
DEADLINE_HORIZON_SECONDS = 90000


def yield_poll_seconds():
    try:
        return max(1.0, float(os.environ.get('CAPELL_RELEASE_YIELD_POLL_SECONDS') or 1))
    except ValueError:
        return 1.0


def run_command(command, cancelled=lambda: False):
    child = None
    pending = []

    def forward(number, frame):
        if child is None:
            pending.append(number)
        elif child.poll() is None:
            child.send_signal(number)

    previous = {number: signal.signal(number, forward) for number in [signal.SIGINT, signal.SIGTERM]}
    try:
        child = subprocess.Popen(command)
        for number in pending:
            if child.poll() is None:
                child.send_signal(number)
        while True:
            try:
                status = child.wait(timeout=yield_poll_seconds())
                break
            except subprocess.TimeoutExpired:
                if cancelled():
                    child.send_signal(signal.SIGTERM)
                    try:
                        status = child.wait(timeout=10.0)
                    except subprocess.TimeoutExpired:
                        child.kill()
                        status = child.wait()
                    break
        return status if status >= 0 else 128 - status
    finally:
        for number, handler in previous.items():
            signal.signal(number, handler)


def live_owner(handle):
    owner = os.environ.get('CAPELL_RELEASE_VERIFICATION_OWNER', '')
    if not re.fullmatch(r'[a-f0-9]{32}', owner):
        return False
    handle.seek(0)
    try:
        record = json.load(handle)
        pid = record.get('pid')
        if record.get('schema') != 1 or record.get('owner') != owner or type(pid) is not int or pid <= 1:
            return False
        os.kill(pid, 0)
    except (ValueError, AttributeError, OSError):
        return False
    return True


def writer_markers(path):
    """Every waiting-writer announcement present: the shared one and each writer's own, never a temporary file.

    The format, and the cases every reader must agree on, are in release-gate-writer-announcement.json beside
    this file, whose bytes are identical in the App, Core and Packages repositories.
    """
    shared = path.with_name(path.name + '.writer-waiting')
    prefix = shared.name + '.'
    try:
        names = os.listdir(path.parent)
    except OSError:
        names = []
    own = sorted(path.parent / name for name in names
                 if name.startswith(prefix) and re.fullmatch(r'[0-9]{1,10}', name[len(prefix):], re.ASCII))
    return ([shared] if shared.exists() else []) + own


def writer_alive(pid):
    if type(pid) is not int or pid <= 1:
        return False
    try:
        os.kill(pid, 0)
    except (ProcessLookupError, OverflowError):
        return False
    except PermissionError:
        return True
    return True


def writer_live(marker, now):
    try:
        record = json.loads(marker.read_text())
        deadline = record['deadline']
        # A JSON number only, never a string or true: float() reads underscores and other scripts' digits that
        # PHP does not, and the only writer writes a number.
        if type(deadline) not in (int, float):
            return False
        deadline = float(deadline)
    except (OSError, ValueError, KeyError, TypeError, OverflowError):
        return False
    # json.loads accepts Infinity and NaN, and a finite deadline beyond the furthest a writer announces would still hold
    # test runs back for good.
    return (isinstance(record, dict) and type(record.get('schema')) is int and record['schema'] == 1
            and math.isfinite(deadline) and now < deadline <= now + DEADLINE_HORIZON_SECONDS
            and writer_alive(record.get('pid')))


def writer_waiting(path):
    """True while a release, attestation or site deploy has announced it is waiting for the exclusive gate."""
    now = time.time()
    return any(writer_live(marker, now) for marker in writer_markers(path))


def refuse_inside_heavy_admission(waiting_for):
    """Admitted heavy work holds host slots; waiting for the gate would keep them idle, so exit 75 and say why."""
    if not os.environ.get('HEAVY_SLOT_OWNER'):
        return
    print(f'{waiting_for}. Refusing to wait for it inside a heavy admission, which would hold its slots idle; '
          'run this again once it ends.', file=sys.stderr, flush=True)
    sys.exit(75)


@contextmanager
def lease(ignore=False):
    if ignore or os.environ.get('CAPELL_NO_RELEASE_LOCK') == '1':
        yield lambda: False
        return
    path = Path(os.environ.get('CAPELL_RELEASE_VERIFICATION_LOCK_PATH',
                               str(Path(tempfile.gettempdir()) / 'capell-release-verification.lock')))
    if not path.is_absolute():
        raise ValueError('Release verification lock requires an absolute path.')
    # A release, attestation or site deploy waiting for the exclusive gate announces itself; new runs queue
    # behind it so a stream of test runs cannot starve it. A run started by a holder of the gate never queues:
    # the writer is waiting for that very holder. The release that owns the gate runs its own lanes.
    release_owner = re.fullmatch(r'[a-f0-9]{32}', os.environ.get('CAPELL_RELEASE_VERIFICATION_OWNER', ''))
    # Only a top-level shared holder yields to a waiting writer; the release that owns the gate, and the lanes it
    # starts, are what that writer waits on.
    yields = os.environ.get(HELD_ENV) != '1' and not release_owner
    if os.environ.get(HELD_ENV) != '1' and not release_owner and writer_waiting(path):
        refuse_inside_heavy_admission('A release or site deploy is queued for the host gate')
        print('Waiting for a release or site deploy that is queued for the host gate.', file=sys.stderr, flush=True)
        while writer_waiting(path):
            time.sleep(1.0)
    with path.open('a+') as handle:
        try:
            fcntl.flock(handle, fcntl.LOCK_SH | fcntl.LOCK_NB)
        except BlockingIOError:
            if live_owner(handle):
                yields = False
            else:
                print('Waiting for full release verification to release the host gate.', file=sys.stderr, flush=True)
                fcntl.flock(handle, fcntl.LOCK_SH)
        previous = os.environ.get(HELD_ENV)
        os.environ[HELD_ENV] = '1'
        try:
            yield lambda: yields and writer_waiting(path)
        finally:
            if previous is None:
                os.environ.pop(HELD_ENV, None)
            else:
                os.environ[HELD_ENV] = previous


def run(command):
    """Run the command under the gate, ending it with exit 75 when a release starts waiting for the gate.

    A new run already queues behind a waiting release; without this a run that started first (a pull request's
    tests receipt, over an hour for the full suite) kept the gate and held the release up behind it. Ending the
    command here stops the host client; a Compose exec's process inside the container is not stopped by it.
    """
    yielded = []
    with lease() as writer_is_waiting:
        def cancelled():
            if writer_is_waiting():
                if not yielded:
                    print('A release or site deploy is waiting for the host gate, so this run ends to let it start. '
                          'Run it again once that release has finished.', file=sys.stderr, flush=True)
                yielded.append(True)
                return True
            return False

        status = run_command(command, cancelled=cancelled)
    return 75 if yielded else status


if __name__ == '__main__':
    if len(sys.argv) < 3 or sys.argv[1] != '--':
        sys.exit('usage: python3 scripts/testing/with-release-lock.py -- <command> [args...]')
    try:
        sys.exit(run(sys.argv[2:]))
    except (OSError, ValueError) as error:
        print(f'Cannot acquire host release verification gate: {error}', file=sys.stderr)
        sys.exit(2)
