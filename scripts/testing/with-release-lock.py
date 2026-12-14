#!/usr/bin/env python3
"""Hold the host release gate until owned command work confirms exit."""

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
import uuid
from contextlib import contextmanager

# The worktree-lease descriptors to pass on (pass_fds), from the one shared module.
LEASE_SCRIPTS = str(Path(__file__).resolve().parents[1] / 'release')
if LEASE_SCRIPTS not in sys.path:
    sys.path.append(LEASE_SCRIPTS)
from lease_descriptors import lease_descriptors  # noqa: E402


# Reader side of the writer announcement (the writer itself is scripts/release-gate-writer.php).
# A run started by a holder of the gate carries this, and never queues behind a waiting writer.
HELD_ENV = 'CAPELL_RELEASE_GATE_HELD'
# No writer announces a deadline more than 24 hours ahead; one further ahead than this never holds test runs back.
DEADLINE_HORIZON_SECONDS = 90000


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


POLL_SECONDS = 0.1
CANCEL_GRACE_SECONDS = 2.0
CONTAINER_HELPER = '/home/capell/current/scripts/testing/with-release-lock.py'
LIFETIME_DIRECTORY = 'CAPELL_COMMAND_LIFETIME_DIRECTORY'
LIFETIME_OWNER = 'CAPELL_COMMAND_LIFETIME_OWNER'
# After cancellation, once our own command group is gone, stop waiting for an
# acknowledgement that can no longer arrive (a vanished container, a registrant
# killed before it deregistered). Unbounded, an orphaned guardian holds the
# lease and its heavy slot forever.
ABANDON_SECONDS = float(os.environ.get('CAPELL_RELEASE_LOCK_ABANDON_SECONDS') or 600)
# Captured at start-up, before a launcher that dies early can be missed.
LAUNCHER = os.getppid()


@contextmanager
def cancellation_signals():
    pending = [0]

    def forward(number, frame):
        if not pending[0]:
            pending[0] = number

    previous = {number: signal.signal(number, forward) for number in
                [signal.SIGHUP, signal.SIGINT, signal.SIGTERM]}
    try:
        yield pending
    finally:
        for number, handler in previous.items():
            signal.signal(number, handler)


def group_active(group):
    """True while the group has live members, False once it has none, None when that cannot be told.

    A created session is ours; dead zombies no longer execute command work.
    """
    try:
        os.killpg(group, 0)
    except ProcessLookupError:
        return False
    except PermissionError:
        # macOS returns EPERM for a group containing only an unreaped zombie.
        # The process table still distinguishes it from live owned work.
        pass
    except OSError:
        return True
    # BSD and Linux disagree about ps -g. Filter an argument-free table instead.
    try:
        listing = subprocess.run(['ps', '-A', '-o', 'pgid=,stat='], capture_output=True,
                                 text=True, timeout=5, check=True).stdout
    except (OSError, subprocess.SubprocessError):
        return None
    return any(fields[0] == str(group) and not fields[1].startswith('Z')
               for row in listing.splitlines() if len(fields := row.split()) == 2)


def leader_exited(child):
    """Whether the command leader has exited, without reaping it (its PID stays reserved)."""
    try:
        return os.waitid(os.P_PID, child.pid, os.WEXITED | os.WNOHANG | os.WNOWAIT) is not None
    except ChildProcessError:
        return True


def group_alive(child):
    """Group liveness that survives an unusable process table.

    With the table unavailable an exited leader is reaped: its group number then
    cannot name a zombie-only group, so signal 0 answers exactly (ESRCH once empty).
    A leader still running keeps the group live. Unknown stays live while the
    leader runs, never because the table could not be read after it finished.
    """
    active = group_active(child.pid)
    if active is not None:
        return active
    if not leader_exited(child):
        return True
    child.wait()
    try:
        os.killpg(child.pid, 0)
    except ProcessLookupError:
        return False
    except OSError:
        pass
    return True


def signal_owned_group(group, number):
    # Only use a PGID allocated by our own start_new_session Popen. Never fall
    # back to signalling a PID, which could now name another process.
    try:
        os.killpg(group, number)
    except ProcessLookupError:
        pass
    except PermissionError:
        print('Cannot signal the owned command group; host lease retained.', file=sys.stderr, flush=True)
    except OSError:
        print('Cannot confirm owned command cancellation; host lease retained.', file=sys.stderr, flush=True)


def parent_exited(pending):
    """A guardian whose launcher died is an orphan: cancel, never idle on."""
    if not pending[0] and LAUNCHER != 1 and os.getppid() != LAUNCHER:
        pending[0] = signal.SIGTERM
        print('Launching process exited; cancelling owned command work.', file=sys.stderr, flush=True)
    return pending[0]


def abandoned(cancelled_at):
    if cancelled_at is None or time.monotonic() < cancelled_at + ABANDON_SECONDS:
        return False
    print(f'Owned command group stopped but exit was not acknowledged within {ABANDON_SECONDS:g} seconds '
          'of cancellation; releasing host lease.', file=sys.stderr, flush=True)
    return True


def normalise_status(status):
    return status if status >= 0 else 128 - status


@contextmanager
def lifetime_scope():
    inherited = os.environ.get(LIFETIME_DIRECTORY)
    owner = os.environ.get(LIFETIME_OWNER)
    registration = None
    parent_directory = None
    closing = None
    temporary = None
    try:
        if inherited is not None or owner is not None:
            if not inherited or not owner or not re.fullmatch(r'[a-f0-9]{32}', owner):
                raise ValueError('Invalid inherited command lifetime ownership.')
            parent_directory = Path(inherited)
            if not parent_directory.is_absolute():
                raise ValueError('Command lifetime directory requires an absolute path.')
            with owned_record(owner, parent_directory) as (_, record):
                closing = record.get('closing')
                if closing is not None and closing not in [signal.SIGHUP, signal.SIGINT, signal.SIGTERM]:
                    raise ValueError('Invalid inherited command cancellation state.')
                if closing is None:
                    registration = parent_directory / (uuid.uuid4().hex + '.active')
                    registration.touch(mode=0o600)
        temporary = tempfile.TemporaryDirectory(prefix='capell-command-lifetime-')
        directory = Path(temporary.name).resolve()
        owner = uuid.uuid4().hex
        (directory / '.lock').touch(mode=0o600)
        record = {'schema': 1, 'owner': owner, 'phase': 'running'}
        if closing is not None:
            record['closing'] = closing
        write_record(directory, record)
        yield directory, owner
    finally:
        if temporary is not None:
            temporary.cleanup()
        if registration is not None:
            registration.unlink(missing_ok=True)


def run_command(command, cancelled=lambda: False, launcher=True):
    with cancellation_signals() as pending, lifetime_scope() as (directory, owner):
        with owned_record(owner, directory) as (_, record):
            if record.get('closing') in [signal.SIGHUP, signal.SIGINT, signal.SIGTERM]:
                return 128 + record['closing']
        environment = dict(os.environ, **{LIFETIME_DIRECTORY: str(directory), LIFETIME_OWNER: owner})
        child = subprocess.Popen(command, start_new_session=True, env=environment,
                                 pass_fds=lease_descriptors())
        try:
            with owned_record(owner, directory) as (_, record):
                record.update(command_pid=child.pid, guardian_pid=os.getpid())
                write_record(directory, record)
        except (OSError, ValueError):
            # Work has started: acknowledgement failure must enter supervision,
            # where unconfirmed lifetime retains the lease, never unwind it.
            print('Cannot persist command ownership; host lease retained.', file=sys.stderr, flush=True)
        deadline = None
        escalated = False
        diagnostic = False
        cancelled_at = None
        while True:
            # Inside a container the exec client legitimately exits for detached
            # work; the host guardian cancels through the receipt instead.
            if (parent_exited(pending) if launcher else pending[0]) and cancelled_at is None:
                cancelled_at = time.monotonic()
            # Keep the leader unreaped until its group drains. Its reserved PID
            # cannot be reused for a foreign group between observation and signal.
            active = group_alive(child)
            try:
                with owned_record(owner, directory) as (_, record):
                    registered_active = any(directory.glob('*.active'))
                    if pending[0] and not record.get('closing'):
                        record['closing'] = pending[0]
                        write_record(directory, record)
            except (OSError, ValueError):
                # Registrations are files in the lifetime directory: with the
                # directory gone none can be live, and nothing could write one.
                registered_active = directory.exists()
                if registered_active and not diagnostic:
                    print('Waiting for owned command lifetime acknowledgement; lease retained.',
                          file=sys.stderr, flush=True)
                    diagnostic = True
            if not active and (not registered_active or abandoned(cancelled_at)):
                status = child.wait()
                return 128 + pending[0] if pending[0] else normalise_status(status)
            if not pending[0]:
                try:
                    if cancelled():
                        pending[0] = signal.SIGTERM
                except (OSError, ValueError):
                    # A broken receipt cannot make a live runner disappear.
                    # Drain its owned work; the host still requires a valid receipt.
                    pending[0] = signal.SIGTERM
                    if not diagnostic:
                        print('Cannot read owned cancellation acknowledgement; draining command work.',
                              file=sys.stderr, flush=True)
                        diagnostic = True
            if pending[0] and deadline is None and active:
                signal_owned_group(child.pid, pending[0])
                deadline = time.monotonic() + CANCEL_GRACE_SECONDS
            elif deadline is not None and registered_active and time.monotonic() >= deadline and not diagnostic:
                print('Waiting for registered command exit acknowledgement; lease retained.',
                      file=sys.stderr, flush=True)
                diagnostic = True
            elif deadline is not None and not escalated and not registered_active and active and time.monotonic() >= deadline:
                signal_owned_group(child.pid, signal.SIGKILL)
                escalated = True
                print('Waiting for the owned command group to stop after cancellation.',
                      file=sys.stderr, flush=True)
            time.sleep(POLL_SECONDS)


def command_directory(owner):
    if not re.fullmatch(r'[a-f0-9]{32}', owner):
        raise ValueError('Invalid container command owner.')
    return Path(tempfile.gettempdir()) / ('capell-release-command-' + owner)


def write_record(directory, record):
    descriptor, name = tempfile.mkstemp(prefix='.state-', dir=directory)
    temporary = Path(name)
    try:
        with os.fdopen(descriptor, 'w') as handle:
            json.dump(record, handle)
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, directory / 'state.json')
    finally:
        temporary.unlink(missing_ok=True)


@contextmanager
def owned_record(owner, directory=None):
    directory = command_directory(owner) if directory is None else directory
    metadata = directory.lstat()
    if directory.is_symlink() or not directory.is_dir() or metadata.st_uid != os.getuid() or metadata.st_mode & 0o077:
        raise ValueError('Container command directory is not private and owned.')
    with (directory / '.lock').open('r+') as handle:
        fcntl.flock(handle, fcntl.LOCK_EX)
        record = json.loads((directory / 'state.json').read_text())
        if not isinstance(record, dict) or record.get('schema') != 1 or record.get('owner') != owner or record.get('phase') not in ['pending', 'running', 'exited']:
            raise ValueError('Container command acknowledgement has the wrong owner or state.')
        yield directory, record


def container_command(action, owner, command=()):
    if action == 'prepare':
        directory = command_directory(owner)
        directory.mkdir(mode=0o700)
        (directory / '.lock').touch(mode=0o600)
        write_record(directory, {'schema': 1, 'owner': owner, 'phase': 'pending'})
    if action in ['prepare', 'status', 'cancel']:
        with owned_record(owner) as (directory, record):
            if action == 'cancel' and record['phase'] != 'exited':
                record['cancelled'] = True
                if record['phase'] == 'pending':
                    record.update(phase='exited', exit=143)
                write_record(directory, record)
            print(json.dumps(record), flush=True)
        return 0
    if action != 'run' or not command:
        raise ValueError('Invalid container command operation.')
    # Launch and cancellation share the same private lock. An acknowledged
    # pending cancellation prevents even a delayed Docker exec from starting.
    with owned_record(owner) as (directory, record):
        if record['phase'] != 'pending':
            return record.get('exit', 125)
        record['phase'] = 'running'
        write_record(directory, record)

    def cancelled():
        with owned_record(owner) as (_, current):
            return current.get('cancelled') is True

    status = run_command(command, cancelled, launcher=False)
    with owned_record(owner) as (directory, record):
        record.update(phase='exited', exit=status)
        write_record(directory, record)
    return status


def split_exec(arguments):
    """Preserve exec options as argv, including values containing whitespace."""
    options = []
    values = {'-e', '--env', '-u', '--user', '-w', '--workdir', '--index', '--detach-keys'}
    flags = {'-T', '--no-TTY', '-d', '--detach', '--privileged', '--interactive'}
    index = 0
    while index < len(arguments) and arguments[index].startswith('-'):
        option = arguments[index]
        options.append(option)
        index += 1
        if option == '--':
            break
        if option in values:
            if index == len(arguments):
                raise ValueError('Missing Compose exec option value.')
            options.append(arguments[index])
            index += 1
        elif option not in flags and not any(option.startswith(value + '=') for value in values | flags) \
                and not any(option.startswith(value) and len(option) > len(value) for value in ['-e', '-u', '-w']):
            raise ValueError('Unsupported Compose exec option.')
    if len(arguments) - index < 2:
        raise ValueError('Compose exec requires a service and command.')
    return options, arguments[index], arguments[index + 1:]


def compose_command(compose, arguments, cancelled=lambda: False):
    options, service, command = split_exec(arguments)
    owner = uuid.uuid4().hex
    # Control commands must remain attached and non-interactive, even when the
    # requested command uses detach or TTY options.
    control_options = []
    detached = any(option in ['-d', '--detach'] or option.startswith(('-d=', '--detach='))
                   and option.split('=', 1)[1].lower() in ['true', '1'] for option in options)
    index = 0
    while index < len(options):
        option = options[index]
        index += 1
        if option in ['-e', '--env', '-u', '--user', '-w', '--workdir', '--index', '--detach-keys']:
            control_options.extend([option, options[index]])
            index += 1
        elif option not in ['-d', '--detach', '-T', '--no-TTY', '--interactive'] \
                and not option.startswith(('-d=', '-T=', '--detach=', '--no-TTY=', '--interactive=')):
            control_options.append(option)
    control = [*compose, 'exec', '-T', *control_options, service, 'python3', CONTAINER_HELPER, '--container']

    def acknowledge(action):
        try:
            result = subprocess.run([*control, action, owner], capture_output=True, text=True, timeout=5)
        except subprocess.SubprocessError:
            # Timeout exceptions contain argv, including private exec env values.
            raise ValueError('Container acknowledgement unavailable.') from None
        if result.returncode:
            raise ValueError('Container acknowledgement unavailable.')
        record = json.loads(result.stdout)
        if not isinstance(record, dict) or record.get('schema') != 1 or record.get('owner') != owner:
            raise ValueError('Container acknowledgement owner mismatch.')
        if record.get('phase') not in ['pending', 'running', 'exited']:
            raise ValueError('Container acknowledgement state mismatch.')
        if record['phase'] == 'exited' and (type(record.get('exit')) is not int or not 0 <= record['exit'] <= 255):
            raise ValueError('Container acknowledgement exit status invalid.')
        return record

    with cancellation_signals() as pending, lifetime_scope() as (directory, scope_owner):
        with owned_record(scope_owner, directory) as (_, scope):
            if scope.get('closing') in [signal.SIGHUP, signal.SIGINT, signal.SIGTERM]:
                return 128 + scope['closing']
        acknowledge('prepare')
        # The command's original exec argv and command argv pass through intact.
        child = subprocess.Popen([*compose, 'exec', *options, service, 'python3', CONTAINER_HELPER,
                                  '--container', 'run', owner, '--', *command], start_new_session=True,
                                 pass_fds=lease_descriptors())
        deadline = None
        escalated = False
        diagnostic = False
        client_status = None
        cancelled_at = None
        while True:
            if not pending[0] and cancelled():
                pending[0] = signal.SIGTERM
            if parent_exited(pending) and cancelled_at is None:
                cancelled_at = time.monotonic()
            client_active = group_alive(child) if client_status is None else False
            if not client_active and client_status is None:
                client_status = normalise_status(child.wait())
                # A client that finished on its own starts the same bound a
                # cancellation does: an acknowledgement that never arrives (the
                # checkout or container is gone) must not hold the lease forever.
                if cancelled_at is None:
                    cancelled_at = time.monotonic()
            delay = POLL_SECONDS
            try:
                cancel = pending[0] or client_status is not None and (client_status != 0 or not detached)
                record = acknowledge('cancel' if cancel else 'status')
                if record['phase'] == 'exited' and not client_active:
                    return 128 + pending[0] if pending[0] else (client_status or record['exit'])
            except (OSError, ValueError, subprocess.SubprocessError):
                delay = 1.0
                if not diagnostic:
                    print('Waiting for owned container command exit acknowledgement; host lease retained.',
                          file=sys.stderr, flush=True)
                    diagnostic = True
            if not client_active and abandoned(cancelled_at):
                return 128 + pending[0] if pending[0] else client_status
            if pending[0] and client_active:
                if deadline is None:
                    signal_owned_group(child.pid, pending[0])
                    deadline = time.monotonic() + CANCEL_GRACE_SECONDS
                elif not escalated and time.monotonic() >= deadline:
                    signal_owned_group(child.pid, signal.SIGKILL)
                    escalated = True
            time.sleep(delay)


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


def live_owner_environment():
    """True when this process runs under the release that owns the gate (it holds the lock itself)."""
    return re.fullmatch(r'[a-f0-9]{32}', os.environ.get('CAPELL_RELEASE_VERIFICATION_OWNER', '')) is not None


def refuse_inside_heavy_admission(waiting_for, handle=None):
    """Work the heavy queue already admitted holds host slots and memory; never wait for the gate holding them.

    Waiting would keep them idle for a whole release verification and starve the
    lanes queued behind it, so exit 75 (temporary failure) and say why.
    """
    if not os.environ.get('HEAVY_SLOT_OWNER'):
        return
    holder = ''
    if handle is not None:
        try:
            handle.seek(0)
            record = json.load(handle)
            if isinstance(record, dict) and type(record.get('pid')) is int:
                holder = f' (pid {record["pid"]})'
        except (OSError, ValueError):
            pass
    print(f'{waiting_for}{holder}. Refusing to wait for it inside a heavy admission, which would hold '
          'its slots idle; run this again once it ends.',
          file=sys.stderr, flush=True)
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
    # A run started by a holder of the gate must never queue behind a waiting writer: that
    # writer is waiting for this very holder to finish.
    nested = os.environ.get(HELD_ENV) == '1'
    # Only a top-level shared holder yields to a waiting writer. The release that owns the gate, and the lanes it
    # starts, are what that writer waits on.
    yields = not nested and not live_owner_environment()
    if not nested and not live_owner_environment() and writer_waiting(path):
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
                if not nested:
                    refuse_inside_heavy_admission('Full release verification holds the host gate', handle)
                print('Waiting for full release verification to release the host gate.', file=sys.stderr, flush=True)
                fcntl.flock(handle, fcntl.LOCK_SH)
        previous = os.environ.get(HELD_ENV)
        os.environ[HELD_ENV] = '1'
        try:
            try:
                poll = max(1.0, float(os.environ.get('CAPELL_RELEASE_YIELD_POLL_SECONDS') or 1))
            except ValueError:
                poll = 1.0
            checked = [time.monotonic()]

            def writer_is_waiting():
                # The command's supervision loop polls every 0.1 seconds; the writer markers are read once a second.
                if not yields or time.monotonic() - checked[0] < poll:
                    return False
                checked[0] = time.monotonic()
                return writer_waiting(path)

            yield writer_is_waiting
        finally:
            if previous is None:
                os.environ.pop(HELD_ENV, None)
            else:
                os.environ[HELD_ENV] = previous


def run_yielding(runner):
    """Run under the gate, ending the command with exit 75 when a release starts waiting for the gate.

    A new run already queues behind a waiting release; without this a run that started first (a pull request's
    tests receipt, over an hour for the full suite) kept the gate and held the release up behind it.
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

        status = runner(cancelled)
    return 75 if yielded else status


def run(command):
    return run_yielding(lambda cancelled: run_command(command, cancelled=cancelled))


if __name__ == '__main__':
    try:
        if len(sys.argv) >= 4 and sys.argv[1] == '--container':
            sys.exit(container_command(sys.argv[2], sys.argv[3], sys.argv[5:]))
        if len(sys.argv) >= 5 and sys.argv[1] == '--compose':
            separator = sys.argv.index('--', 2)
            sys.exit(run_yielding(lambda cancelled: compose_command(sys.argv[2:separator], sys.argv[separator + 1:],
                                                                    cancelled=cancelled)))
        if len(sys.argv) < 3 or sys.argv[1] != '--':
            raise ValueError('usage: with-release-lock.py -- <command> [args...]')
        sys.exit(run(sys.argv[2:]))
    except (OSError, ValueError) as error:
        print(f'Cannot acquire host release verification gate: {error}', file=sys.stderr)
        sys.exit(2)
