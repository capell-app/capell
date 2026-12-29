"""scripts/release-ready.py against a fake gh: only green runs on the very commit count."""
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
COMMIT = 'a' * 40
FAKE_GH = '''#!/usr/bin/env python3
import json, os, sys
state = json.load(open(os.environ['FAKE_STATE']))
with open(os.environ['FAKE_STATE'] + '.calls', 'a') as calls:
    calls.write(' '.join(sys.argv[1:]) + chr(10))
if len(open(os.environ['FAKE_STATE'] + '.calls').readlines()) in state.get('fail_calls', []):
    raise SystemExit('HTTP 502: Bad Gateway')
if sys.argv[1] == 'api' and '/compare/main...' in sys.argv[2]:
    print(json.dumps({'status': state.get('compared', 'behind')}))
if sys.argv[1] == 'workflow' and sys.argv[3] in state.get('refuse', []):
    raise SystemExit('HTTP 404: workflow not found on the default branch')
if sys.argv[1] == 'api' and '/runs?' in sys.argv[2]:
    print(json.dumps({'workflow_runs': state['runs'].get(sys.argv[2].split('/workflows/')[1].split('/')[0], [])}))
'''


def run(number, conclusion='success', event='workflow_dispatch', sha=COMMIT, title='Check'):
    return {'id': number, 'name': f'Check {number}', 'html_url': f'https://example.test/{number}', 'event': event,
            'display_title': title, 'head_sha': sha, 'status': 'completed' if conclusion else 'in_progress', 'conclusion': conclusion}


class ReleaseReadyTest(unittest.TestCase):
    def call(self, mode, runs, commit=COMMIT, limit='0.3', **state):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'gh').write_text(FAKE_GH)
            (root / 'gh').chmod(stat.S_IRWXU)
            (root / 'list.txt').write_text('# comment\none.yml\ntwo.yml\n')
            (root / 'state').write_text(json.dumps({'runs': runs, **state}))
            result = subprocess.run(
                ['python3', '-B', str(ROOT / 'scripts/release-ready.py'), mode, commit],
                capture_output=True, text=True, timeout=60,
                env={**os.environ, 'PATH': f'{root}:{os.environ["PATH"]}', 'FAKE_STATE': str(root / 'state'),
                     'RELEASE_READY_LIST': str(root / 'list.txt'), 'RELEASE_READY_PAUSE': '0.01',
                     'RELEASE_READY_LIMIT': limit, 'GITHUB_STEP_SUMMARY': str(root / 'summary')},
            )
            calls = root / 'state.calls'
            summary = root / 'summary'
            return (result, calls.read_text() if calls.exists() else '', summary.read_text() if summary.exists() else '')

    def test_is_green_when_every_check_is_green_on_the_commit(self):
        result, _, summary = self.call('wait', {'one.yml': [run(1)], 'two.yml': [run(2, event='push')]}, limit='30')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('| Check 1 | ✅ success | [1](https://example.test/1) |', summary)

    def test_is_red_for_anything_else(self):
        for name, two in {
            'failed': [run(2, 'failure')],
            'skipped': [run(2, 'skipped')],
            'cancelled': [run(2, 'cancelled')],
            'failed after a green one': [run(2), run(3, 'failure')],
            'never started': [],
            'never ends': [run(2, None)],
            'green on another commit': [run(2, sha='b' * 40)],
            'green for a pull request': [run(2, event='pull_request')],
            'green for one part only': [run(2, title='Part only: 253930141')],
            'failed, then green for one part only': [run(2, 'failure'), run(3, title='Part only: 253930141')],
            'green, then failed for one part': [run(2), run(3, 'failure', title='Part only: 253930141')],
        }.items():
            with self.subTest(name):
                result, _, summary = self.call('wait', {'one.yml': [run(1)], 'two.yml': two})
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertIn('❌', summary)

    def test_asks_again_when_github_gives_no_answer(self):
        # The limit only ends a hang: a busy machine takes longer than a moment to ask again.
        result, _, _ = self.call('wait', {'one.yml': [run(1)], 'two.yml': [run(2)]}, fail_calls=[1, 3], limit='30')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_starts_the_whole_check_while_one_part_of_it_runs(self):
        _, calls, _ = self.call('start', {'one.yml': [run(1)], 'two.yml': [run(2, None, title='Part only: 7')]})
        self.assertIn('workflow run two.yml', calls)

    def test_starts_only_what_is_not_green_or_running(self):
        result, calls, _ = self.call('start', {'one.yml': [run(1)], 'two.yml': [run(2, 'failure')]})
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn(f'workflow run two.yml --repo capell-app/capell --ref release-ready/{COMMIT}', calls)
        self.assertNotIn('workflow run one.yml', calls)
        _, calls, _ = self.call('start', {'one.yml': [run(1)], 'two.yml': [run(2, None)]})
        self.assertNotIn('workflow run', calls)

    def test_says_which_check_could_not_be_started_and_starts_the_others(self):
        result, calls, _ = self.call('start', {}, refuse=['one.yml'])
        self.assertEqual(result.returncode, 1)
        self.assertIn('one.yml could not be started', result.stdout)
        self.assertIn('workflow run two.yml', calls)

    def test_refuses_a_commit_that_main_does_not_contain(self):
        green = {'one.yml': [run(1)], 'two.yml': [run(2)]}
        for mode in ('start', 'wait'):
            for compared in ('ahead', 'diverged'):
                with self.subTest(f'{mode}, {compared}'):
                    result, calls, _ = self.call(mode, {} if mode == 'start' else green, compared=compared)
                    self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                    self.assertIn('is not on main', result.stdout)
                    self.assertNotIn('workflow run', calls)
                    self.assertNotIn('git/refs', calls)
            result, _, _ = self.call(mode, green, compared='identical')
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_takes_nothing_but_a_full_commit(self):
        for commit in ('main', 'a' * 39, '--all'):
            result, calls, _ = self.call('start', {}, commit=commit)
            self.assertEqual((result.returncode, calls), (2, ''))

    def test_lists_only_workflows_that_can_be_started_by_hand(self):
        lines = (ROOT / '.github/ci/release-ready.txt').read_text().splitlines()
        names = [line for line in lines if line and not line.startswith('#')]
        self.assertTrue(names)
        for name in names:
            workflow = (ROOT / '.github/workflows' / name).read_text()
            self.assertIn('\n  workflow_dispatch:', workflow, name)
            # A run by hand for one part must say so in its name, or it is taken for the whole check.
            if re.search(r'\n  workflow_dispatch:\n    inputs:', workflow):
                self.assertRegex(workflow, r"\nrun-name: .*'Part only: ", name)


if __name__ == '__main__':
    unittest.main()
