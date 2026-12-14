#!/usr/bin/env python3
"""Exercise native Composer and Docker dispatch against the host release gate."""

import fcntl
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import selectors
import shlex
import shutil
import subprocess
import tempfile
import time
import unittest

ROOT = Path(__file__).resolve().parents[2]
# ./capell runs in this checkout and refuses a test path that does not exist there, so the single-file dispatch
# checks name one that does: the Pest file that runs this script. Docker is stubbed, so it never runs.
FOCUSED_TEST = 'tests/Unit/ReleaseVerificationLockTest.php'
# Hang ceiling for every wait on a child: a host busy with parallel Pest workers and release lanes
# slows these launches down, so only a genuine hang may fail them, never a slow start.
HANG_CEILING_SECONDS = 180
# One test shares this budget across all its waits, so several slow waits cannot add up past the
# 300 second ceiling of the Pest test that runs this file.
TEST_BUDGET_SECONDS = 240


class ReleaseVerificationLockTest(unittest.TestCase):
    def test_cli_hook_keeps_debug_and_exit_checks_precise(self):
        config = (ROOT / '.pre-commit-config.yaml').read_text()
        block = config.split('- id: checkfordebugging', 1)[1].split('- id:', 1)[0]
        entry = re.search(r'(?m)^\s*entry:\s*(.+)$', block)
        self.assertIsNotNone(entry)
        command = shlex.split(entry.group(1))
        excluded = re.search(r'exclude: (.+)', block).group(1)
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / 'fixture.php'
            for statement, expected in [
                ('json.dump(record, lock)', 0),
                ('du' + 'mp(value)', 1),
                ('d' + 'd(value)', 1),
                ('ex' + 'it(1)', 1),
                ('sys.ex' + 'it(1)', 1),
            ]:
                source.write_text(statement)
                result = subprocess.run([*command, str(source)], cwd=ROOT, capture_output=True, text=True)
                self.assertEqual(result.returncode, expected, result.stdout + result.stderr)
        for path in ['scripts/testing/with-release-lock.py', 'tests/Shell/release-verification-lock.py']:
            self.assertIsNotNone(re.fullmatch(excluded, path), path)
        for path in ['app/Actions/Unexpected.php', 'scripts/testing/unapproved.py', 'tests/Shell/unapproved.py']:
            self.assertIsNone(re.fullmatch(excluded, path), path)

    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='capell-release-dispatch-')
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.budget_ends = time.monotonic() + TEST_BUDGET_SECONDS
        self.path = self.root / 'release.lock'
        # A private heavy-slot root keeps admission exercised without queueing
        # behind, or blocking, real host-wide heavy work.
        # The load cap is host-wide, so a busy host (or an admitted `heavy run`
        # parent) must not queue these children: lift the cap for this pool only.
        # Memory admission reads the host kernel too: under macOS warn pressure the
        # guard admits one run per 10 s even into a private pool, so the many
        # wrapper launches here would queue past the caller's timeout. Inject
        # normal readings so only this fixture's own lock decides who waits.
        self.environment = dict(os.environ, CAPELL_RELEASE_VERIFICATION_LOCK_PATH=str(self.path),
                                HEAVY_SLOT_ROOT=str(self.root / 'heavy-slots'), HEAVY_MAX_LOAD='1000000',
                                HEAVY_VM_PRESSURE_LEVEL='1', HEAVY_MEMORY_FREE_PERCENT='100',
                                HEAVY_SWAP_USED_PERCENT='0')
        # Admission and gate state inherited from a parent `heavy run`, a release
        # or the host shell describes the real pool and lock, not this fixture.
        # `composer test` runs this file under with-lock.php, which marks its
        # children as gate holders; inherited, that mark stops every helper here
        # from queueing behind the fixture's writer.
        for name in ['CAPELL_RELEASE_VERIFICATION_OWNER', 'CAPELL_RELEASE_GATE_HELD', 'CAPELL_NO_RELEASE_LOCK',
                     'COMPOSER', 'COMPOSER_VENDOR_DIR', 'HEAVY_SLOT_OWNER', 'HEAVY_SLOT_ENABLED', 'HEAVY_SLOT_GUARD',
                     'CAPELL_HEAVY_ADMITTED',
                     'CAPELL_NO_LOCK', 'CAPELL_HEAVY_WEIGHT', 'CAPELL_HEAVY_LABEL', 'HEAVY_SWAP_USED_FILE',
                     'HEAVY_MIN_FREE_PCT', 'HEAVY_MIN_FREE_PERCENT', 'HEAVY_MAX_SWAP_PERCENT', 'HEAVY_MEMORY_FILE']:
            self.environment.pop(name, None)
        self.php = shutil.which('php')
        self.assertIsNotNone(self.php)

    def test_admission_ignores_host_memory_pressure(self):
        for name, value in {'HEAVY_VM_PRESSURE_LEVEL': '1', 'HEAVY_MEMORY_FREE_PERCENT': '100',
                            'HEAVY_SWAP_USED_PERCENT': '0'}.items():
            self.assertEqual(self.environment.get(name), value, name)
        for _ in range(3):
            output, error = self.helper().communicate(timeout=self.ceiling())
            self.assertEqual(output, 'ran\n', error)
            # Admission must not have queued the child, however long the host took to start it.
            self.assertNotIn('waiting for', error)

    def start(self, command, cwd=None, **environment):
        child = subprocess.Popen(command, cwd=cwd or ROOT, env={**self.environment, **environment},
                                 text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        self.addCleanup(self.stop, child)
        return child

    def ceiling(self):
        return max(1.0, min(HANG_CEILING_SECONDS, self.budget_ends - time.monotonic()))

    def stop(self, child):
        if child.poll() is None:
            child.terminate()
        child.communicate(timeout=self.ceiling())

    def waits(self, child):
        diagnostic = ''
        deadline = time.monotonic() + self.ceiling()
        with selectors.DefaultSelector() as selector:
            selector.register(child.stderr, selectors.EVENT_READ)
            while 'release verification' not in diagnostic:
                self.assertTrue(selector.select(timeout=max(0, deadline - time.monotonic())), diagnostic)
                line = child.stderr.readline()
                self.assertTrue(line, diagnostic)
                diagnostic += line
                self.assertLess(time.monotonic(), deadline)
        self.assertIsNone(child.poll())

    def helper(self, **environment):
        return self.start([self.php, str(ROOT / 'scripts/with-lock.php'), 'capell-release-verification', '--',
                           self.php, '-r', 'echo "ran\\n";'], **environment)

    def announce(self, pid=None, deadline=None, name=None):
        """Write a waiting writer's announcement, as App's gate_writer does, and return its path."""
        marker = self.path.with_name(name or f'{self.path.name}.writer-waiting.{os.getpid()}')
        marker.write_text(json.dumps({'schema': 1, 'pid': pid or os.getpid(),
                                      'deadline': deadline or time.time() + 3600}))
        return marker

    def queued(self, child):
        """Wait until the child says it is queued behind the writer, and has not run its command."""
        deadline = time.monotonic() + self.ceiling()
        diagnostic = ''
        with selectors.DefaultSelector() as selector:
            selector.register(child.stderr, selectors.EVENT_READ)
            while 'queued for the host gate' not in diagnostic:
                self.assertTrue(selector.select(timeout=max(0, deadline - time.monotonic())), diagnostic)
                line = child.stderr.readline()
                self.assertTrue(line, diagnostic)
                diagnostic += line
        # A second of polling: the command must still not have run while the writer is announced.
        time.sleep(1.5)
        self.assertIsNone(child.poll(), diagnostic)

    def materialise(self, case, values):
        directory = Path(tempfile.mkdtemp(dir=self.root))
        lock = directory / 'capell-release-verification.lock'

        def substitute(value):
            if isinstance(value, dict):
                return {key: substitute(item) for key, item in value.items()}
            return values.get(value, value) if isinstance(value, str) else value

        for name, spec in case['files'].items():
            for placeholder in ('$LIVE', '$DEAD'):
                name = name.replace(placeholder, str(values[placeholder]))
            path = directory / name.replace('$LOCK', lock.name)
            if spec.get('directory'):
                path.mkdir()
            elif 'raw' in spec:
                raw = spec['raw']
                for placeholder in sorted(values, key=len, reverse=True):
                    raw = raw.replace(placeholder, json.dumps(values[placeholder]))
                path.write_text(raw)
            else:
                path.write_text(json.dumps(substitute(spec['json'])))
        return lock

    # The reader and the format are copied byte for byte between repositories (App carries the format and its own
    # reader). Change them in App, Core and Packages together and update this pin in each: a copy edited in one
    # repository alone fails here.
    SHARED_BLOBS = {
        'scripts/release-gate-writer.php': 'a2b45f32beb1bd93839cb489a520ef89c63ef6c7',
        'scripts/testing/release-gate-writer-announcement.json': '08e6636f917ac90454861ae6f7e8f08dd2a174de',
    }

    def test_the_shared_reader_and_format_match_the_copies_in_the_other_repositories(self):
        for relative, blob in self.SHARED_BLOBS.items():
            contents = (ROOT / relative).read_bytes()
            with self.subTest(relative):
                self.assertEqual(hashlib.sha1(b'blob %d\0' % len(contents) + contents).hexdigest(), blob)

    def test_both_readers_agree_with_the_shared_announcement_format(self):
        cases = json.loads((ROOT / 'scripts/testing/release-gate-writer-announcement.json').read_text())
        self.assertEqual(cases['format'], 1)
        finished = subprocess.Popen(['true'])
        finished.wait()
        now = time.time()
        values = {'$LIVE': os.getpid(), '$LIVE_STRING': str(os.getpid()), '$DEAD': finished.pid,
                  '$FUTURE': now + 3600.5, '$FUTURE_INT': int(now) + 3600, '$FUTURE_STRING': str(now + 3600.5),
                  '$FUTURE_UNDERSCORED': f'{int(now) + 3600:_}', '$FUTURE_NUL': f'{int(now) + 3600}\0',
                  '$FUTURE_ARABIC': str(int(now) + 3600).translate(str.maketrans('0123456789', '٠١٢٣٤٥٦٧٨٩')),
                  '$FUTURE_LATEST': now + 86405, '$TOO_FAR': now + 90060,
                  '$PAST': now - 60}
        self.assertEqual(set(values), set(cases['placeholders']) - {'$LOCK'})
        locks = [self.materialise(case, values) for case in cases['cases']]
        specification = importlib.util.spec_from_file_location('with_release_lock',
                                                               ROOT / 'scripts/testing/with-release-lock.py')
        helper = importlib.util.module_from_spec(specification)
        specification.loader.exec_module(helper)
        php = subprocess.run([self.php, '-r', 'require $argv[1]; echo json_encode(array_map('
                              'static fn (string $lock): bool => capellReleaseWriterWaiting($lock), '
                              'array_slice($argv, 2)));',
                              str(ROOT / 'scripts/release-gate-writer.php'), *map(str, locks)],
                             capture_output=True, text=True, timeout=self.ceiling())
        self.assertEqual(php.returncode, 0, php.stderr)
        for case, lock, php_waiting in zip(cases['cases'], locks, json.loads(php.stdout), strict=True):
            with self.subTest(case['name']):
                self.assertIs(helper.writer_waiting(lock), case['waiting'], 'with-release-lock.py')
                self.assertIs(php_waiting, case['waiting'], 'with-lock.php')

    def test_native_helper_queues_behind_a_waiting_writer_then_runs(self):
        marker = self.announce()
        child = self.helper()
        self.queued(child)
        marker.unlink()
        output, error = child.communicate(timeout=self.ceiling())
        self.assertEqual(child.returncode, 0, error)
        self.assertEqual(output, 'ran\n')

    def test_python_helper_queues_behind_a_waiting_writer_then_runs(self):
        marker = self.announce(name=self.path.name + '.writer-waiting')
        child = self.start(['python3', str(ROOT / 'scripts/testing/with-release-lock.py'), '--',
                            self.php, '-r', 'echo "ran\n";'])
        self.queued(child)
        marker.unlink()
        output, error = child.communicate(timeout=self.ceiling())
        self.assertEqual(child.returncode, 0, error)
        self.assertEqual(output, 'ran\n')

    def test_admitted_heavy_work_refuses_to_queue_behind_a_waiting_writer(self):
        self.announce()
        for command in [[self.php, str(ROOT / 'scripts/with-lock.php'), 'capell-release-verification', '--'],
                        ['python3', str(ROOT / 'scripts/testing/with-release-lock.py'), '--']]:
            with self.subTest(command[1]):
                child = self.start([*command, self.php, '-r', 'echo "ran\n";'],
                                   HEAVY_SLOT_OWNER=json.dumps({'token': 'c' * 32}))
                output, error = child.communicate(timeout=self.ceiling())
                self.assertEqual(child.returncode, 75, error)
                self.assertEqual(output, '')
                self.assertIn('queued for the host gate. Refusing to wait', error)

    def test_runs_started_under_the_gate_never_queue_behind_the_writer_waiting_for_them(self):
        # The outer run takes the gate shared; a writer then announces itself and waits for that run. A run the
        # outer one starts must go ahead, or the writer and the outer run wait for each other.
        marker = self.path.with_name(self.path.name + '.writer-waiting')
        announcer = self.root / 'announce.py'
        announcer.write_text('import json, sys, time\n'
                             'open(sys.argv[1], "w").write(json.dumps({"schema": 1, "pid": int(sys.argv[2]), '
                             '"deadline": time.time() + 3600}))\n')
        inner = [self.php, str(ROOT / 'scripts/with-lock.php'), 'capell-release-verification', '--',
                 self.php, '-r', 'echo getenv("CAPELL_RELEASE_GATE_HELD"), "\\n";']
        script = (f'python3 {shlex.quote(str(announcer))} {shlex.quote(str(marker))} {os.getpid()} && '
                  + shlex.join(inner))
        for outer in [[self.php, str(ROOT / 'scripts/with-lock.php'), 'capell-release-verification', '--'],
                      ['python3', str(ROOT / 'scripts/testing/with-release-lock.py'), '--']]:
            with self.subTest(outer[1]):
                # The outer run is a holder a writer now waits on, so it would end with 75 at its next poll; keep it
                # quiet for the test's length, as the inner run is what is being checked.
                child = self.start([*outer, 'sh', '-c', script], CAPELL_RELEASE_YIELD_POLL_SECONDS='600')
                output, error = child.communicate(timeout=self.ceiling())
                self.assertTrue(marker.exists(), 'the writer never announced itself')
                marker.unlink()
                self.assertEqual(child.returncode, 0, error)
                self.assertEqual(output, '1\n')
                self.assertNotIn('queued for the host gate', error)

    def test_the_release_that_owns_the_gate_does_not_queue_behind_a_writer(self):
        # The release's own lanes run with its owner token while it may still be announced as a waiting writer.
        self.announce()
        for command in [[self.php, str(ROOT / 'scripts/with-lock.php'), 'capell-release-verification', '--'],
                        ['python3', str(ROOT / 'scripts/testing/with-release-lock.py'), '--']]:
            with self.subTest(command[1]):
                child = self.start([*command, self.php, '-r', 'echo "ran\\n";'],
                                   CAPELL_RELEASE_VERIFICATION_OWNER='a' * 32)
                output, error = child.communicate(timeout=self.ceiling())
                self.assertEqual(child.returncode, 0, error)
                self.assertEqual(output, 'ran\n')
                self.assertNotIn('queued for the host gate', error)

    def test_native_helper_waits_and_preserves_wrong_owner_record(self):
        with self.path.open('w+') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            record = {'schema': 1, 'owner': 'a' * 32, 'pid': os.getpid()}
            json.dump(record, lock)
            lock.flush()
            child = self.helper(CAPELL_RELEASE_VERIFICATION_OWNER='b' * 32, CAPELL_NO_LOCK='1')
            self.waits(child)
            self.assertEqual(json.loads(self.path.read_text()), record)
        output, error = child.communicate(timeout=self.ceiling())
        self.assertEqual(child.returncode, 0, error)
        self.assertEqual(output, 'ran\n')

    def test_admitted_heavy_work_refuses_instead_of_holding_its_slots_idle(self):
        with self.path.open('w+') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            json.dump({'schema': 1, 'owner': 'a' * 32, 'pid': os.getpid()}, lock)
            lock.flush()
            child = self.helper(HEAVY_SLOT_OWNER=json.dumps({'token': 'c' * 32}))
            output, error = child.communicate(timeout=self.ceiling())
        self.assertEqual(child.returncode, 75, error)
        self.assertEqual(output, '')
        self.assertIn(f'(pid {os.getpid()})', error)
        self.assertIn('Refusing to wait', error)

    def test_native_helper_accepts_only_live_owner_or_explicit_opt_out(self):
        for environment in [{'CAPELL_RELEASE_VERIFICATION_OWNER': 'a' * 32}, {'CAPELL_NO_RELEASE_LOCK': '1'}]:
            with self.path.open('w+') as lock:
                fcntl.flock(lock, fcntl.LOCK_EX)
                json.dump({'schema': 1, 'owner': 'a' * 32, 'pid': os.getpid()}, lock)
                lock.flush()
                child = self.helper(**environment)
                output, error = child.communicate(timeout=self.ceiling())
            self.assertEqual(child.returncode, 0, error)
            self.assertEqual(output, 'ran\n')

    def test_canonical_native_composer_preflight_waits_then_runs(self):
        scripts = self.root / 'scripts'
        scripts.mkdir()
        for name in ('with-lock.php', 'heavy-admission.php', 'release-gate-writer.php'):
            shutil.copyfile(ROOT / 'scripts' / name, scripts / name)
        (scripts / 'run-preflight.php').write_text('<?php echo "preflight-ran\\n";')
        canonical = json.loads((ROOT / 'composer.json').read_text())['scripts']
        definition = {'name': 'fixture/release-dispatch', 'config': {'process-timeout': 0}, 'scripts': {
            name: canonical['preflight'] if name == 'preflight' else '@php -r \'echo "preflight-ran\\n";\''
            for name in canonical}}
        (self.root / 'composer.json').write_text(json.dumps(definition))
        composer = shutil.which('composer')
        self.assertIsNotNone(composer)
        with self.path.open('a+') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            child = self.start([self.php, composer, 'run', '--no-interaction', 'preflight'], cwd=self.root)
            self.waits(child)
            focused = self.start([self.php, '-r', 'echo "focused-ran\\n";'])
            output, error = focused.communicate(timeout=self.ceiling())
            self.assertEqual(focused.returncode, 0, error)
            self.assertEqual(output, 'focused-ran\n')
            self.assertIsNone(child.poll())
        output, error = child.communicate(timeout=self.ceiling())
        self.assertEqual(child.returncode, 0, error)
        self.assertTrue(output)
        self.assertTrue(all(line == 'preflight-ran' for line in output.splitlines()), output)

    def fake_docker_environment(self):
        binary = self.root / 'bin'
        binary.mkdir()
        docker = binary / 'docker'
        helper = ROOT / 'scripts/testing/with-release-lock.py'
        # Full-scope runs go through the guardian, which drives the container helper over `compose exec`; stand in
        # for the container by running the real helper here, recording what it was asked to run instead of running it.
        docker.write_text(
            '#!/bin/sh\n'
            'if [ "$1 $2 $3" = "compose version " ] || [ "$1 $2" = "compose version" ]; then exit 0; fi\n'
            'case "$*" in\n'
            '  *"with-release-lock.py --container run "*)\n'
            '    printf "%s\\n" "$*"\n'
            f'    while [ "$1" != --container ]; do shift; done; shift; owner="$2"\n'
            f'    exec python3 {shlex.quote(str(helper))} --container run "$owner" -- true ;;\n'
            '  *"with-release-lock.py --container "*)\n'
            f'    while [ "$1" != --container ]; do shift; done; shift\n'
            f'    exec python3 {shlex.quote(str(helper))} --container "$@" ;;\n'
            'esac\n'
            'printf "%s\\n" "$*"\n')
        docker.chmod(0o700)
        return {'PATH': str(binary) + os.pathsep + self.environment['PATH']}

    def test_actual_docker_wrapper_waits_but_single_file_dispatch_is_unaffected(self):
        environment = self.fake_docker_environment()
        with self.path.open('a+') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            child = self.start(['./capell', 'preflight'], **environment)
            self.waits(child)
            focused = self.start(['./capell', 'pest', FOCUSED_TEST], **environment)
            output, error = focused.communicate(timeout=self.ceiling())
            self.assertEqual(focused.returncode, 0, error)
            self.assertIn(f'vendor/bin/pest {FOCUSED_TEST}', output)
            self.assertNotIn('CAPELL_NO_RELEASE_LOCK=1', output)
            self.assertIsNone(child.poll())
        output, error = child.communicate(timeout=self.ceiling())
        self.assertEqual(child.returncode, 0, error)
        self.assertIn('env CAPELL_NO_RELEASE_LOCK=1 composer preflight', output)

    def test_composer_test_sequence_preserves_forwarded_options(self):
        scripts = self.root / 'scripts'
        scripts.mkdir()
        for name in ('with-lock.php', 'heavy-admission.php', 'release-gate-writer.php'):
            shutil.copyfile(ROOT / 'scripts' / name, scripts / name)
        canonical = json.loads((ROOT / 'composer.json').read_text())['scripts']
        marker = '@php -r \'echo json_encode(array_slice($argv, 1)), "\\n";\' --'
        definition = {'name': 'fixture/release-dispatch', 'config': {'process-timeout': 0}, 'scripts': {
            name: canonical['test'] if name == 'test' else marker for name in canonical}}
        (self.root / 'composer.json').write_text(json.dumps(definition))
        composer = shutil.which('composer')
        self.assertIsNotNone(composer)
        arguments = ['--filter=ForwardedSelection', 'tests/ForwardedTest.php']
        child = self.start([self.php, composer, 'run', '--no-interaction', 'test', '--', *arguments], cwd=self.root)
        output, error = child.communicate(timeout=self.ceiling())
        self.assertEqual(child.returncode, 0, error)
        self.assertTrue(output)
        self.assertTrue(all(json.loads(line) == arguments for line in output.splitlines()), output)

    def test_generic_docker_commands_share_the_same_gate(self):
        environment = self.fake_docker_environment()
        for arguments in [['exec', 'composer', 'preflight'], ['run', 'composer', 'coverage'], ['exec', 'vendor/bin/pest']]:
            with self.path.open('a+') as lock:
                fcntl.flock(lock, fcntl.LOCK_EX)
                child = self.start(['./capell', *arguments], **environment)
                self.waits(child)
                focused = self.start(['./capell', 'exec', 'vendor/bin/pest', FOCUSED_TEST], **environment)
                output, error = focused.communicate(timeout=self.ceiling())
                self.assertEqual(focused.returncode, 0, error)
                self.assertNotIn('CAPELL_NO_RELEASE_LOCK=1', output)
            output, error = child.communicate(timeout=self.ceiling())
            self.assertEqual(child.returncode, 0, error)
            self.assertIn('env CAPELL_NO_RELEASE_LOCK=1', output)

    def test_only_test_file_arguments_select_the_focused_exception(self):
        for arguments, expected in [([], 'full'), (['tests/Unit'], 'full'),
                                    (['--configuration=/tmp/tests/phpunit.php'], 'full'),
                                    (['--configuration', '/tmp/tests/phpunit.php'], 'full'),
                                    (['tests/ExampleTest.php', 'tests/OtherTest.php'], 'full'),
                                    (['tests/ExampleTest.php', 'tests/Unit'], 'full'),
                                    (['--filter=ExampleTest.php'], 'full'),
                                    (['tests/ExampleTest.php'], 'focused'),
                                    (['/tmp/tests/ExampleTest.php'], 'focused'),
                                    (['--path=tests/ExampleTest.php'], 'focused'),
                                    (['--path=/tmp/tests/ExampleTest.php'], 'focused')]:
            child = self.start(['bash', '-c', 'source "$1"; shift; capell_test_verification_scope "$@"',
                                'scope', str(ROOT / 'scripts/testing/release-lock-bridge.sh'), *arguments])
            output, error = child.communicate(timeout=self.ceiling())
            self.assertEqual(child.returncode, 0, error)
            self.assertEqual(output, expected + '\n', arguments)


if __name__ == '__main__':
    unittest.main()
