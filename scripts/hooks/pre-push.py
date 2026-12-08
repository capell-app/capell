#!/usr/bin/env python3
"""Check pushed commits in an isolated checkout without stashing user edits."""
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
        print('Turbo push: this checkout has no vendor/, so the deferred checks will report "did not run". '
              'Provision it with bash scripts/init-worktree.sh.', file=sys.stderr)
    for source in ('pre-push.py', 'pre-commit.py'):
        shutil.copy2(Path(__file__).with_name(source), job / source)
    (job / 'input').write_bytes(incoming)
    (job / 'updates.json').write_text(json.dumps(updates))
    with open(job / 'input', 'rb') as stdin, open(log, 'wb') as output:
        process = subprocess.Popen([sys.executable, str(job / 'pre-push.py'), '--deferred', str(job), remote, url], cwd=root,
                                   stdin=stdin, stdout=output, stderr=subprocess.STDOUT, start_new_session=True)
    (job / 'pid').write_text(f'{process.pid}\n')
    print(f'Turbo deferred checks: {log} (pid {process.pid})', file=sys.stderr)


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


def report(root, updates, body):
    branch = next((b[len('refs/heads/'):] for _, _, b, _ in updates if b.startswith('refs/heads/')), None)
    gh = shutil.which('gh')
    if branch and gh:
        found = safe.capture([gh, 'pr', 'list', '--repo', 'capell-app/capell', '--head', branch, '--state', 'open', '--json', 'number', '--jq', '.[0].number // empty'], cwd=root)
        number = found.stdout.decode().strip()
        if found.returncode or (number and safe.capture([gh, 'pr', 'comment', number, '--repo', 'capell-app/capell', '--body', body], cwd=root).returncode):
            return 1
    return 0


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
            report(root, updates, body)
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
        try:
            cancel_older_jobs(Path(sys.argv[2]))
            head = remote_head(root, url, branch)
            if head is not None and head != target:
                raise Superseded()
            if (root / 'composer.json').is_file() and not (root / 'vendor').is_dir():
                # A light worktree: the slow checks would fail on a missing vendor/bin and post a false failure
                # (2026-12-08: #1709's arch check posted "exit 1" for "Could not open input file: vendor/bin/pest").
                body = (f'Turbo deferred checks for {target} did not run: this checkout has no vendor/. Nothing failed. '
                        'Provision it (bash scripts/init-worktree.sh), then push a new commit or run the slow checks by hand.')
                print(body)
                report(root, updates, body)
                shutil.rmtree(sys.argv[2], ignore_errors=True)
                print('EXIT=75')
                return 75
            finished = watch_for_supersession(root, url, target, branch)
            try:
                status = run_checks(root, remote, url, incoming, updates, legacy, deferred=True)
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
        body = f'Turbo deferred checks for {git(root, "rev-parse", f"{updates[0][1]}^{{commit}}").decode().strip()}: exit {status}.'
        print(body)
        status = report(root, updates, body) or status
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
                if subprocess.run(args, cwd=snapshot, env=run_env, check=False).returncode:
                    raise safe.HookFailure('Pre-push checks failed in the isolated snapshot.')
    return 0


if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except (OSError, ValueError, KeyError, TypeError, UnicodeError, safe.HookFailure) as error:
        print(f'Capell pre-push refused: {error}', file=sys.stderr)
        raise SystemExit(1)
