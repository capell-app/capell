#!/usr/bin/env python3
"""Check pushed commits in an isolated checkout without stashing user edits."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import threading
import time

spec = importlib.util.spec_from_file_location('safe_commit', Path(__file__).with_name('pre-commit.py'))
safe = importlib.util.module_from_spec(spec)
spec.loader.exec_module(safe)


def git(root, *args, env=None, input_bytes=None):
    return safe.run(['git', *args], cwd=root, env=env, input_bytes=input_bytes)


# Turbo defers only these slow checks until the remote has the pushed commit.
# Secrets, security and guard hooks always run before the push.
SLOW_HOOK = re.compile(r'phpstan|analysis|test')
SAFETY_HOOK = re.compile(r'secret|credential|security|private-key|gitleaks|trufflehog|guard|integrity')


def turbo_enabled():
    switch = Path(os.environ.get('XDG_CONFIG_HOME') or Path.home() / '.config') / 'capell/turbo'
    return os.environ.get('TURBO') == '1' or switch.is_file()


def hook_ids(snapshot):
    config = (snapshot / '.pre-commit-config.yaml').read_text()
    return re.findall(r'^\s*-\s*id:\s*[\'"]?([^\s\'"#]+)', config, re.M)


def is_slow(hook):
    return bool(SLOW_HOOK.search(hook)) and not SAFETY_HOOK.search(hook)


def wait_until_advertised(root, url, updates):
    # Only hermetic shell tests shorten the confirmation wait.
    deadline = time.monotonic() + int(os.environ.get('CAPELL_TEST_TURBO_PUSH_WAIT_SECONDS', '600'))
    def advertised(update):
        found = safe.capture(['git', 'ls-remote', '--refs', '--', url, update[2]], cwd=root)
        return found.returncode == 0 and found.stdout.split()[:1] == [git(root, 'rev-parse', f'{update[1]}^{{object}}').strip()]

    while True:
        if all(advertised(update) for update in updates):
            return True
        if time.monotonic() > deadline:
            return False
        time.sleep(1)


def defer(root, remote, url, incoming, updates):
    """Start a detached copy of this hook that runs the slow checks once the push lands."""
    head = git(root, 'rev-parse', 'HEAD').decode().strip()
    branch = next((b for _, _, b, _ in updates if b.startswith('refs/heads/')), updates[0][2])
    name = re.sub(r'^refs/(heads/)?', '', branch).replace('%', '%25').replace('/', '%2F')
    directory = Path.home() / '.local/state/turbo-push'
    directory.mkdir(parents=True, exist_ok=True)
    log = directory / f'{name}-{head}.log'
    job = Path(f'{log}.job')
    try:
        job.mkdir()
    except FileExistsError:
        return
    if (root / 'composer.json').is_file() and not (root / 'vendor').is_dir():
        print('Turbo push: this checkout has no vendor/; the deferred checks clone one for the pushed composer.lock '
              '(installing it once per lock when none exists yet).', file=sys.stderr)
    for source in ('pre-push.py', 'pre-commit.py'):
        shutil.copy2(Path(__file__).with_name(source), job / source)
    (job / 'input').write_bytes(incoming)
    (job / 'updates.json').write_text(json.dumps(updates))
    with open(job / 'input', 'rb') as stdin, open(log, 'wb') as output:
        process = subprocess.Popen([sys.executable, str(job / 'pre-push.py'), '--deferred', str(job), remote, url], cwd=root,
                                   stdin=stdin, stdout=output, stderr=subprocess.STDOUT, start_new_session=True)
    (job / 'pid').write_text(f'{process.pid}\n')
    print(f'Turbo deferred checks: {log} (pid {process.pid})', file=sys.stderr)


class VendorUnavailable(Exception):
    """No vendor/ matching the pushed composer.lock could be provided, so the slow checks cannot run (nothing failed)."""


# Keyed by the sha256 of composer.lock: one entry per dependency set, shared by every light worktree's deferred checks.
VENDOR_CACHE_REPOSITORY = 'capell'
VENDOR_CACHE_KEEP_DAYS = 14
# About 300 MB each: at most this many entries are kept, the most recently used first.
VENDOR_CACHE_MAX_ENTRIES = 4
# A dot-directory is a staging, stale or expired copy; one older than this was left by a killed job.
VENDOR_CACHE_LEFTOVER_SECONDS = 3600


def vendor_cache_root():
    base = os.environ.get('CAPELL_VENDOR_CACHE') or Path(os.environ.get('XDG_CACHE_HOME') or Path.home() / '.cache') / 'capell/vendor'
    return Path(base) / VENDOR_CACHE_REPOSITORY


def clone_tree(source, destination):
    """A copy-on-write clone on APFS (cp -c), a plain copy elsewhere. Links are copied as links, never followed, and the
    copy is never a symlink: Composer derives the application base from vendor/'s real path, so a linked vendor/ would
    load another checkout's sources."""
    if source.is_symlink():
        # cp -P copies a linked operand as a link, so dump-autoload would then write through it into another checkout.
        raise VendorUnavailable(f'{source} is a symlink; a linked vendor/ is never cloned')
    for flags in (['-c', '-R', '-P'], ['-R', '-P']):
        try:
            copied = safe.capture(['cp', *flags, str(source), str(destination)], cwd=destination.parent, timeout=1800).returncode == 0
        except safe.HookFailure as error:
            raise VendorUnavailable(f'could not copy {source}: {error}')
        if copied and destination.is_dir() and not destination.is_symlink():
            return
        if destination.is_symlink():
            destination.unlink()
        shutil.rmtree(destination, ignore_errors=True)
    raise VendorUnavailable(f'could not copy {source}')


def installed_matches(vendor, lock_bytes):
    """True when vendor/'s installed packages are exactly the lock's (name, version and dist reference)."""
    try:
        locked = json.loads(lock_bytes)
        installed = json.loads((vendor / 'composer/installed.json').read_text())
    except (OSError, ValueError):
        return False

    def packages(entries):
        return {p['name']: (p.get('version'), (p.get('dist') or {}).get('reference')) for p in entries}

    return packages(locked.get('packages', []) + locked.get('packages-dev', [])) == packages(installed.get('packages', []))


def stray_link(vendor):
    """The first link inside vendor/ whose target is missing or lies outside vendor/, else None.

    Composer's own links (vendor/bin, relative and inside the tree) stay. A link into another worktree's vendor/ is
    copied as a link by clone_tree (cp -P): once that worktree is deleted every clone of the entry crashes on it
    (2026-12-09: composer.lock 2e60dfe6 held links into a removed .capell-wt/cap5105/vendor/filament)."""
    root = os.path.realpath(vendor)
    for directory, names, files in os.walk(vendor):
        for name in names + files:
            path = os.path.join(directory, name)
            if not os.path.islink(path):
                continue
            target = os.path.realpath(path)
            if not os.path.exists(target) or os.path.commonpath([root, target]) != root:
                return path
    return None


def cached_vendor(entry, lock_bytes):
    """A cache entry is used only when its stored lock is byte-identical to the pushed one, its vendor/ matches it and
    no link in it dangles or leaves it."""
    try:
        if entry.is_symlink() or (entry / 'vendor').is_symlink():
            return False
        return ((entry / 'composer.lock').read_bytes() == lock_bytes and installed_matches(entry / 'vendor', lock_bytes)
                and stray_link(entry / 'vendor') is None)
    except OSError:
        return False


def store_vendor(cache, key, vendor, lock_bytes):
    """Publish vendor/ as the cache entry for key: built in a private directory, then renamed into place, so a reader
    never sees a half-written entry and two pushes building the same entry cannot corrupt it (the loser's rename fails
    and its copy is discarded). Failing to store never fails the checks."""
    try:
        cache.mkdir(parents=True, exist_ok=True)
        staging = Path(tempfile.mkdtemp(prefix=f'.{key}.', dir=cache))
    except OSError as error:
        print(f'Could not create the vendor cache under {cache}: {error}')
        return
    try:
        clone_tree(vendor, staging / 'vendor')
        (staging / 'composer.lock').write_bytes(lock_bytes)
        os.rename(staging, cache / key)
        print(f'Stored vendor/ for composer.lock {key[:12]} in {cache}.')
    except (OSError, VendorUnavailable):
        pass
    finally:
        shutil.rmtree(staging, ignore_errors=True)
    prune_cache(cache, key)


def remove_entry(cache, path):
    """Rename aside first, so a reader never clones a half-deleted entry, then delete."""
    doomed = cache / f'.{path.name.lstrip(".")}.removed.{os.getpid()}.{time.monotonic_ns()}'
    try:
        os.rename(path, doomed)
    except OSError:
        return
    if doomed.is_symlink():
        doomed.unlink()
    else:
        shutil.rmtree(doomed, ignore_errors=True)


def prune_cache(cache, keep):
    """Remove leftovers of killed jobs (dot-directories older than an hour), entries unused for VENDOR_CACHE_KEEP_DAYS,
    and the least recently used entries beyond VENDOR_CACHE_MAX_ENTRIES. The entry for keep is never removed."""
    if not cache.is_dir():
        return
    now = time.time()
    entries = []
    for path in cache.iterdir():
        try:
            age = now - path.lstat().st_mtime
        except OSError:
            continue
        if path.name.startswith('.'):
            if age > VENDOR_CACHE_LEFTOVER_SECONDS:
                if path.is_symlink() or not path.is_dir():
                    path.unlink(missing_ok=True)
                else:
                    shutil.rmtree(path, ignore_errors=True)
        elif path.name != keep:
            entries.append((age, path))
    entries.sort(key=lambda item: item[0])
    room = VENDOR_CACHE_MAX_ENTRIES - (1 if (cache / keep).exists() else 0)
    for index, (age, path) in enumerate(entries):
        if index >= room or age > VENDOR_CACHE_KEEP_DAYS * 86400:
            remove_entry(cache, path)


def heavy_command(env, label, command):
    """Run under the host's heavy queue at weight 1, unless already inside a reservation or the queue is absent."""
    heavy = shutil.which('heavy', path=env.get('PATH'))
    if heavy is None or env.get('HEAVY_SLOT_OWNER'):
        return command
    return [heavy, 'run', '-w', '1', label, '--', *command]


def provide_vendor(root, snapshot, env):
    """Give a snapshot pushed from a light worktree (no vendor/) a private vendor/ matching the pushed composer.lock.

    Sources, in order: the shared cache entry for the lock's sha256, the primary checkout's vendor/ when its lock is
    byte-identical and its install matches, else a composer install inside the snapshot. Each is cloned in, never
    linked, and the pushing worktree and the primary checkout are only ever read.
    """
    lock = snapshot / 'composer.lock'
    if not lock.is_file():
        raise VendorUnavailable('the pushed commit has no composer.lock')
    lock_bytes = lock.read_bytes()
    key = hashlib.sha256(lock_bytes).hexdigest()
    cache = vendor_cache_root()
    entry = cache / key
    composer = shutil.which('composer', path=env.get('PATH'))
    if composer is None:
        raise VendorUnavailable('composer is not installed')
    primary = safe.primary_checkout(root)
    prune_cache(cache, key)
    if (entry.exists() or entry.is_symlink()) and not cached_vendor(entry, lock_bytes):
        # An entry whose stored lock or install no longer matches its key, or that is a link, is never used; drop it.
        remove_entry(cache, entry)
    if cached_vendor(entry, lock_bytes):
        os.utime(entry)
        clone_tree(entry / 'vendor', snapshot / 'vendor')
        source = f'the vendor cache ({entry})'
    elif (primary != root and not (primary / 'vendor').is_symlink() and (primary / 'composer.lock').is_file()
          and (primary / 'composer.lock').read_bytes() == lock_bytes and installed_matches(primary / 'vendor', lock_bytes)):
        # Never cached: a local edit in the primary's vendor/ would otherwise be shared by every later push.
        clone_tree(primary / 'vendor', snapshot / 'vendor')
        source = f'the primary checkout ({primary})'
    else:
        print(f'No vendor/ matches composer.lock {key[:12]}; running composer install for it (once per lock).')
        timeout = int(os.environ.get('CAPELL_TEST_VENDOR_INSTALL_TIMEOUT_SECONDS', '3600'))  # shortened only by shell tests
        try:
            installed = safe.capture(heavy_command(env, 'core-deferred-vendor', [composer, 'install', '--no-interaction', '--no-scripts', '--prefer-dist']),
                                     cwd=snapshot, env=env, timeout=timeout)
        except safe.HookFailure as error:
            # A timeout is the machine, not the commit: report it as not run.
            shutil.rmtree(snapshot / 'vendor', ignore_errors=True)
            raise VendorUnavailable(f'composer install for composer.lock {key[:12]} did not finish: {error}')
        if installed.returncode or not installed_matches(snapshot / 'vendor', lock_bytes):
            output = (installed.stdout + installed.stderr).decode(errors='replace').strip().splitlines()
            shutil.rmtree(snapshot / 'vendor', ignore_errors=True)
            raise VendorUnavailable(f'composer install for composer.lock {key[:12]} failed (exit {installed.returncode}): ' + ' / '.join(output[-8:]))
        store_vendor(cache, key, snapshot / 'vendor', lock_bytes)
        print(f'Turbo deferred checks: vendor/ from composer install for composer.lock {key[:12]}.')
        return
    # A copied Testbench skeleton can hold a link an earlier checkout created; Testbench makes its own when needed.
    skeleton_link = snapshot / 'vendor/orchestra/testbench-core/laravel/vendor'
    if skeleton_link.is_symlink():
        skeleton_link.unlink()
    # The copied autoloader was generated for another commit's tree: regenerate it for this one, inside the snapshot.
    if (snapshot / 'vendor').is_symlink():
        raise VendorUnavailable('the cloned vendor/ is a symlink')
    try:
        dumped = safe.capture([composer, 'dump-autoload', '--no-interaction', '--no-scripts', '--no-plugins'], cwd=snapshot, env=env, timeout=1800)
    except safe.HookFailure as error:
        raise VendorUnavailable(f'composer dump-autoload did not finish: {error}')
    if dumped.returncode:
        raise VendorUnavailable('composer dump-autoload failed: ' + dumped.stderr.decode(errors='replace').strip()[-500:])
    print(f'Turbo deferred checks: vendor/ for composer.lock {key[:12]} cloned from {source}.')


class ChecksFailed(safe.HookFailure):
    """The pre-push hooks failed; checks names the hook ids pre-commit reported as failed."""

    def __init__(self, checks):
        super().__init__('Pre-push checks failed in the isolated snapshot' + (f": {' '.join(checks)}" if checks else '.'))
        self.checks = checks


def run_hooks(args, cwd, env):
    """Runs pre-commit, passing its output through, and returns the exit code and the ids of the hooks that failed."""
    process = subprocess.Popen(args, cwd=cwd, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    failed = []
    for raw in process.stdout:
        sys.stdout.buffer.write(raw)
        sys.stdout.flush()
        # pre-commit prints '- hook id: <id>' under each hook that failed.
        found = re.match(rb'- hook id: (\S+)', raw)
        if found and found.group(1).decode() not in failed:
            failed.append(found.group(1).decode())
    return process.wait(), failed


class Superseded(BaseException):
    """The branch moved on while this deferred job waited or ran: its result would describe a dead head."""


def remote_head(root, url, branch):
    """The branch's head on the remote: a sha, '' when the branch is gone, None when the remote cannot be read."""
    found = safe.capture(['git', 'ls-remote', '--refs', '--', url, branch], cwd=root)
    if found.returncode:
        return None
    return (found.stdout.split()[:1] or [b''])[0].decode()


def cancel_older_jobs(job):
    """A deferred job for an older head of the same branch is superseded by this push: stop it (its process group)."""
    stem, _, own_head = job.name.removesuffix('.log.job').rpartition('-')
    for other in job.parent.iterdir():
        if other == job or not other.name.endswith('.log.job') or other.name.removesuffix('.log.job').rpartition('-')[0] != stem:
            continue
        try:
            pid = int((other / 'pid').read_text().strip())
        except (OSError, ValueError):
            continue
        # The pid must still be that job, not a reused number: its command line names the job directory.
        command = safe.capture(['ps', '-o', 'args=', '-p', str(pid)], cwd=job.parent)
        if command.returncode or str(other).encode() not in command.stdout:
            continue
        try:
            os.killpg(pid, signal.SIGTERM)
            print(f'Stopped the deferred job for an older head of this branch: {other.name} (pid {pid}).')
        except OSError:
            pass


def watch_for_supersession(root, url, target, branch):
    """Stop this job (and the checks it runs, queued or running) once the branch head on the remote is no longer target."""
    interval = float(os.environ.get('CAPELL_TURBO_SUPERSEDE_POLL_SECONDS', '60'))
    finished = threading.Event()

    def watch():
        while not finished.wait(interval):
            head = remote_head(root, url, branch)
            if head is not None and head != target and not finished.is_set():
                # The deferred job leads its own session (defer() starts it so), so the group is this job and its checks.
                if os.getpgid(0) == os.getpid():
                    os.killpg(os.getpid(), signal.SIGTERM)
                else:
                    os.kill(os.getpid(), signal.SIGTERM)
                return

    threading.Thread(target=watch, daemon=True).start()
    return finished


def superseded_note(root, url, target, branch):
    head = remote_head(root, url, branch)
    moved = 'a deleted branch' if head == '' else (head or 'a newer push')
    return f'Turbo deferred checks for {target}: superseded by {moved}; no result posted.'


def report(root, updates, body, state=None, sha=None, description=None):
    """Post body on the branch's open PR and, when a state is given, set the turbo-deferred commit status on sha.

    A plain pass needs no comment: the status says it. merge-pr.sh lets comments decide before it reads the status, so a
    pass still gets its comment when this sha already has a non-pass comment (a failure it must clear), and when the
    status could not be set, so a pass is never lost.
    """
    branch = next((b[len('refs/heads/'):] for _, _, b, _ in updates if b.startswith('refs/heads/')), None)
    gh = shutil.which('gh')
    status_set = bool(gh and sha and state and set_status(root, gh, sha, state, description or body))
    number = None
    if branch and gh:
        found = safe.capture([gh, 'pr', 'list', '--repo', 'capell-app/capell', '--head', branch, '--state', 'open', '--json', 'number', '--jq', '.[0].number // empty'], cwd=root)
        if found.returncode:
            return 1
        number = found.stdout.decode().strip()
    if status_set and state == 'success' and not (number and earlier_result_comment(root, gh, number, sha)):
        return 0
    if number and safe.capture([gh, 'pr', 'comment', number, '--repo', 'capell-app/capell', '--body', body], cwd=root).returncode:
        return 1
    return 0


def earlier_result_comment(root, gh, number, sha):
    """True when the PR already has a comment for sha that is not a pass, or the comments cannot be read."""
    result = safe.capture([gh, 'pr', 'view', number, '--repo', 'capell-app/capell', '--json', 'comments', '--jq', '.comments[].body | @json'], cwd=root)
    if result.returncode:
        return True
    prefix = f'Turbo deferred checks for {sha}'
    bodies = [json.loads(line) for line in result.stdout.decode().splitlines() if line.strip()]
    return any(body.startswith(prefix) and f'{prefix}: exit 0.' not in body for body in bodies)


def set_status(root, gh, sha, state, description):
    """Set the turbo-deferred commit status that merge tooling reads; True when GitHub accepted it."""
    result = safe.capture([gh, 'api', f'repos/capell-app/capell/statuses/{sha}', '-f', f'state={state}', '-f', 'context=turbo-deferred', '-f', f'description={description[:140]}'], cwd=root)
    return result.returncode == 0


def main():
    deferred = sys.argv[1:2] == ['--deferred']
    arguments = sys.argv[3:] if deferred else sys.argv[1:]
    if len(arguments) != 2 or os.environ.get('SKIP') or os.environ.get('PRE_COMMIT_ALLOW_NO_CONFIG'):
        raise safe.HookFailure('Invalid push arguments or hook-skipping environment options.')
    remote, url = arguments
    incoming = sys.stdin.buffer.read()
    turbo = deferred or turbo_enabled()
    root = Path(os.fsdecode(git(Path.cwd(), 'rev-parse', '--show-toplevel')).strip()).resolve()
    head = git(root, 'rev-parse', '--verify', 'HEAD').decode().strip()
    objects = Path(os.fsdecode(git(root, 'rev-parse', '--git-path', 'objects')).strip())
    objects = (root / objects).resolve()
    common = Path(os.fsdecode(git(root, 'rev-parse', '--git-common-dir')).strip())
    common = (root / common).resolve()
    git_dir = git(root, 'rev-parse', '--absolute-git-dir').decode().strip()
    legacy = common / 'hooks/pre-push.legacy'
    info = common / 'info/attributes'
    if '\n' in str(objects) or (info.is_file() and info.stat().st_size):
        raise safe.HookFailure('Local checkout attributes or the object path cannot safely be reproduced.')
    updates = []
    for line in incoming.decode().splitlines():
        local, target, branch, previous = line.rsplit(maxsplit=3)
        if set(target) == {'0'}:
            continue
        if set(previous) != {'0'} and safe.capture(['git', 'cat-file', '-e', previous], cwd=root).returncode == 0:
            start = previous
        else:
            ancestors = git(root, 'rev-list', target, '--topo-order', '--reverse', '--not', f'--remotes={remote}').decode().splitlines()
            if not ancestors:
                continue
            roots = git(root, 'rev-list', '--max-parents=0', target).decode().splitlines()
            start = None if ancestors[0] in roots else git(root, 'rev-parse', f'{ancestors[0]}^').decode().strip()
        updates.append((local, target, branch, start))
    if deferred:
        # The remote-tracking refs have moved since the push; reuse the ranges it checked.
        updates = [tuple(update) for update in json.loads(Path(sys.argv[2], 'updates.json').read_text())]
    if not updates and not legacy.exists():
        return 0
    if turbo and not deferred:
        if legacy.exists() or legacy.is_symlink():
            raise safe.HookFailure('Refused turbo push: the preserved legacy hook cannot be separated into safety and slow checks. Push without turbo.')
        print('Turbo push: secrets, security and guard hooks run now; slow analysis runs after the push.', file=sys.stderr)
    if deferred:
        if not wait_until_advertised(root, url, updates):
            body = 'Turbo deferred checks did not run: the push was not confirmed in time. Push again without turbo to run them.'
            print(body)
            report(root, updates, body, 'failure', git(root, 'rev-parse', f'{updates[0][1]}^{{commit}}').decode().strip(), 'Not run: the push was not confirmed in time')
            # Release the claim so a retried push of the same commit can defer again.
            shutil.rmtree(sys.argv[2], ignore_errors=True)
            print('EXIT=1')
            return 1
        # A newer push of the branch makes this result worthless: check before taking a heavy slot, and stop at once if
        # the head moves while the checks wait or run (2026-12-08: six of ten queued jobs were for superseded heads).
        target = git(root, 'rev-parse', f'{updates[0][1]}^{{commit}}').decode().strip()
        branch = next((b for _, _, b, _ in updates if b.startswith('refs/heads/')), updates[0][2])

        def stop(signum, frame):
            raise Superseded()

        signal.signal(signal.SIGTERM, stop)
        failed_checks = []
        try:
            cancel_older_jobs(Path(sys.argv[2]))
            head = remote_head(root, url, branch)
            if head is not None and head != target:
                raise Superseded()
            finished = watch_for_supersession(root, url, target, branch)
            try:
                status = run_checks(root, remote, url, incoming, updates, legacy, deferred=True)
            except VendorUnavailable as error:
                # A light worktree whose lock has no vendor/ anywhere and could not be installed: say so, never post a
                # failure (2026-12-08: #1709's arch check posted "exit 1" for "Could not open input file: vendor/bin/pest").
                finished.set()
                body = f'Turbo deferred checks for {target} did not run: no vendor/ for this composer.lock ({error}). Nothing failed.'
                print(body)
                report(root, updates, body, 'error', target, f'Not run: no vendor/ for this composer.lock ({error})')
                shutil.rmtree(sys.argv[2], ignore_errors=True)
                print('EXIT=75')
                return 75
            except ChecksFailed as error:
                print(f'Deferred checks failed: {error}')
                status = 1
                failed_checks = error.checks
            except safe.HookFailure as error:
                print(f'Deferred checks failed: {error}')
                status = 1
            finished.set()
        except Superseded:
            signal.signal(signal.SIGTERM, signal.SIG_IGN)
            print(superseded_note(root, url, target, branch))
            print('EXIT=75')
            return 75
        signal.signal(signal.SIGTERM, signal.SIG_DFL)
        checked = git(root, 'rev-parse', f'{updates[0][1]}^{{commit}}').decode().strip()
        body = f'Turbo deferred checks for {checked}: exit {status}.'
        if status and failed_checks:
            # Named in the words merge-pr.sh reads, so it can say which check to rerun by hand.
            body += f" Failed: {' '.join(failed_checks)}."
        print(body)
        # Descriptions use the prefixes merge-pr.sh reads: Passed:, Failed: <checks>, Not run:.
        description = ('Failed: ' + ' '.join(failed_checks)) if status and failed_checks else (f'Failed: exit {status}' if status else 'Passed: deferred checks')
        status = report(root, updates, body, 'failure' if status else 'success', checked, description) or status
        print(f'EXIT={status}')
        return status
    run_checks(root, remote, url, incoming, updates, legacy, deferred=False, turbo=turbo)
    if turbo and updates:
        defer(root, remote, url, incoming, updates)
    return 0


def run_checks(root, remote, url, incoming, updates, legacy, *, deferred, turbo=True):
    head = git(root, 'rev-parse', '--verify', 'HEAD').decode().strip()
    objects = (root / Path(os.fsdecode(git(root, 'rev-parse', '--git-path', 'objects')).strip())).resolve()
    git_dir = git(root, 'rev-parse', '--absolute-git-dir').decode().strip()
    fmt = git(root, 'rev-parse', '--show-object-format').decode().strip()
    env = safe.clean_environment()
    php = Path('/opt/homebrew/opt/php@8.4/bin/php')
    if php.is_file() and os.access(php, os.X_OK):
        env['PATH'] = str(php.parent) + os.pathsep + env.get('PATH', '')
    jobs = [(head, [], True)] if not deferred and (legacy.exists() or legacy.is_symlink()) else []
    for update in updates:
        target_commit = git(root, 'rev-parse', f'{update[1]}^{{commit}}').decode().strip()
        jobs.append((target_commit, [update], False))
    for snapshot_head, snapshot_updates, run_legacy in jobs:
        with tempfile.TemporaryDirectory(prefix='capell-pre-push-') as directory:
            snapshot = (Path(directory) / 'snapshot').resolve()
            snapshot.mkdir()
            template = Path(directory) / 'empty-template'
            template.mkdir()
            git(snapshot, 'init', '-q', f'--template={template}', f'--object-format={fmt}', str(snapshot), env=env)
            (snapshot / '.git/hooks').mkdir(exist_ok=True)
            (snapshot / '.git/objects/info/alternates').write_text(str(objects) + '\n')
            (snapshot / '.git/HEAD').write_text(snapshot_head + '\n')
            git(snapshot, 'read-tree', snapshot_head, env=env)
            entries = git(snapshot, 'ls-files', '--stage', '-z', env=env).split(b'\0')
            names = []
            symlinks = []
            for entry in filter(None, entries):
                metadata, name = entry.split(b'\t', 1)
                mode = metadata.split(b' ', 1)[0]
                if mode in (b'160000', b'040000') or name.startswith(b'-'):
                    raise safe.HookFailure('Submodules, sparse entries and leading-dash paths are unsupported by the push snapshot.')
                if mode == b'120000':
                    symlinks.append(os.fsdecode(name))
                names.append(name)
            if names:
                attrs = git(snapshot, 'check-attr', '--cached', '-z', '--stdin', 'filter', 'text', 'eol', 'working-tree-encoding', 'ident', env=env, input_bytes=b'\0'.join(names) + b'\0').split(b'\0')
                if len(attrs) != len(names) * 15 + 1:
                    raise safe.HookFailure('Incomplete checkout attributes.')
                values = {}
                for i in range(0, len(attrs) - 1, 3):
                    name, attr, value = attrs[i:i+3]
                    values.setdefault(name, {})[attr] = value
                for name, row in values.items():
                    if any(row.get(a) not in (b'unspecified', b'unset') for a in (b'filter', b'working-tree-encoding', b'ident')) or (row.get(b'text') != b'unset' and row.get(b'eol') not in (b'lf', b'crlf')):
                        raise safe.HookFailure(f'Unsupported checkout attributes for {os.fsdecode(name)!r}.')
            git(snapshot, 'checkout-index', '--all', '--force', env=env)
            safe.validate_symlinks(snapshot, symlinks)
            unknown_hooks = not safe.known_hook_config(snapshot) or run_legacy
            safe.copy_dependencies(root, snapshot, include_vendor=True, include_node=unknown_hooks)
            # A light worktree has no vendor/ to copy. The slow checks (deferred, or every check without turbo) need one
            # (2026-12-08: they never ran on builder pushes), so provide one matching the pushed composer.lock.
            if (deferred or not turbo) and (snapshot / 'composer.json').is_file() and not (root / 'vendor').exists():
                provide_vendor(root, snapshot, env)
            safe.validate_symlinks(snapshot, symlinks)
            safe.validate_dependencies(root, snapshot, env)
            # The guard resolves its analysis base and origin inside this private repository.
            source_env = dict(env, GIT_DIR=git_dir, GIT_WORK_TREE=str(root))
            origin = safe.capture(['git', 'remote', 'get-url', 'origin'], cwd=snapshot, env=source_env)
            if origin.returncode == 0:
                git(snapshot, 'config', '--local', 'remote.origin.url', os.fsdecode(origin.stdout).strip(), env=env)
            base = os.environ.get('CAPELL_PRE_PUSH_ANALYSIS_BASE', 'origin/main')
            resolved = safe.capture(['git', 'rev-parse', '--verify', '--quiet', base], cwd=root)
            if resolved.returncode == 0:
                env['CAPELL_PRE_PUSH_ANALYSIS_BASE'] = os.fsdecode(resolved.stdout).strip()
            # The existing analysis guard refuses dirty PHP in the real checkout.
            # Its copy inside the snapshot cannot see those edits, so enforce the
            # same boundary here as well as running the guard itself below.
            def normalise(value):
                value = re.sub(r'^git@github\.com:', 'https://github.com/', value)
                return re.sub(r'/$', '', re.sub(r'\.git$', '', value))

            if (snapshot / 'scripts/guards/pre-push-analysis.sh').is_file():
                if origin.returncode:
                    raise safe.HookFailure('Cannot resolve origin for the existing pre-push analysis guard.')
                if not deferred and normalise(url) == normalise(os.fsdecode(origin.stdout).strip()) and any(branch.startswith('refs/heads/') for _, _, branch, _ in snapshot_updates):
                    for _, target, branch, _ in snapshot_updates:
                        if branch.startswith('refs/heads/') and git(root, 'rev-parse', f'{target}^{{commit}}').decode().strip() != head:
                            raise safe.HookFailure('The pushed branch commit is not checked out; check it out before pushing.')
                    if resolved.returncode:
                        raise safe.HookFailure(f'Unknown pre-push analysis base {base}; fetch it or set CAPELL_PRE_PUSH_ANALYSIS_BASE.')
                    changed = git(root, 'diff', '--name-only', '--diff-filter=ACMR', '-z', f'{os.fsdecode(resolved.stdout).strip()}...HEAD').split(b'\0')
                    paths = [os.fsdecode(name) for name in changed if re.match(rb'^(?:packages|tests)/.+\.php$|^scripts/benchmark-boot.*\.php$', name) and (snapshot / os.fsdecode(name)).is_file()]
                    if paths and git(root, 'diff', '--name-only', '-z', 'HEAD', '--', *paths):
                        raise safe.HookFailure('Changed PHP files have uncommitted edits; commit or stash them before pushing.')
            if run_legacy and legacy.is_symlink():
                raise safe.HookFailure('Legacy pre-push hook is a symlink; review it first.')
            if run_legacy and legacy.exists() and os.access(legacy, os.X_OK):
                if '138fd403232d2ddd5efb44317e38bf03' in legacy.read_text(errors='replace'):
                    raise safe.HookFailure('Legacy pre-push is another framework hook; review it first.')
                isolated = snapshot / '.git/hooks/pre-push.legacy'
                shutil.copy2(legacy, isolated)
                before = git(snapshot, 'write-tree', env=env)
                result = subprocess.run([str(isolated), remote, url], cwd=snapshot, env=env, input=incoming, check=False)
                if result.returncode or before != git(snapshot, 'write-tree', env=env) or git(snapshot, 'diff', '--no-ext-diff', '--binary', env=env):
                    raise safe.HookFailure('Legacy pre-push failed or modified the isolated snapshot.')
            executable = shutil.which('pre-commit')
            if executable is None:
                raise safe.HookFailure('pre-commit is not installed.')
            for local, target, branch, start in snapshot_updates:
                args = [executable, 'run', '--hook-stage', 'pre-push', '--remote-name', remote, '--remote-url', url, '--local-branch', local, '--remote-branch', branch]
                if start is None:
                    args += ['--all-files']
                else:
                    args += ['--from-ref', start, '--to-ref', target, '--files', '.pre-commit-config.yaml']
                run_env = env
                if turbo:
                    ids = hook_ids(snapshot)
                    skipped = [i for i in ids if is_slow(i) != deferred]
                    run_env = dict(env, SKIP=','.join(skipped)) if skipped else env
                    if deferred and not any(is_slow(i) for i in ids):
                        continue
                code, failed = run_hooks(args, snapshot, run_env)
                if code:
                    raise ChecksFailed(failed)
    return 0


if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except (OSError, ValueError, KeyError, TypeError, UnicodeError, safe.HookFailure, VendorUnavailable) as error:
        print(f'Capell pre-push refused: {error}', file=sys.stderr)
        raise SystemExit(1)
