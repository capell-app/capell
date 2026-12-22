#!/usr/bin/env python3
"""No tracked file may carry an internal ticket number, whichever kind of file a pull request changes."""
from pathlib import Path
import re
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
CHECK = ROOT / 'scripts/check-ticket-references.py'
# Numbers are assembled from parts so that this file passes the check it tests.
NUMBER = 'CAP-' + '1234'


class TicketReferenceTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.repository = Path(directory.name).resolve()
        subprocess.run(['git', 'init', '-q'], cwd=self.repository, check=True)

    def write(self, path, contents, track=True):
        file = self.repository / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_bytes(contents if isinstance(contents, bytes) else contents.encode())
        if track:
            subprocess.run(['git', 'add', '-f', '--', path], cwd=self.repository, check=True)

    def check(self):
        return subprocess.run(['python3', '-B', str(CHECK)], cwd=self.repository, capture_output=True, text=True)

    def test_a_number_is_rejected_in_every_kind_of_file(self):
        for path in ('docs/guide.md', '.github/workflows/ci.yml', 'scripts/run.sh', 'config/app.php',
                     '.agents/docs/rule.md', 'README.md', 'packages/core/src/Page.php'):
            with self.subTest(path=path):
                self.write(path, f'first\nsee {NUMBER}\n')
                result = self.check()
                self.assertEqual(result.returncode, 1, result.stderr)
                self.assertIn(f'{path}:2: {NUMBER}', result.stdout)
                self.write(path, 'first\n')
        self.assertEqual(self.check().returncode, 0)

    def test_text_that_carries_a_number(self):
        for text in ('// CAP-' + '1234: reason', "'CAP-" + "0001 Golden Path'", 'cap-' + '1234', 'cap_' + '1234',
                     'function cap' + '0532CorePolicyActor()', '.capell-wt/cap' + '5105/vendor',
                     'PrepareCap' + '1234Evidence', 'test_cap' + '1234_case'):
            with self.subTest(text=text):
                self.write('docs/guide.md', text)
                self.assertEqual(self.check().returncode, 1)

    def test_ordinary_text_passes(self):
        for text in ('CAP-XXXX', 'Handicap-' + '1234', 'recap' + '1234', 'cap 12', 'capell-4'):
            with self.subTest(text=text):
                self.write('docs/guide.md', text)
                result = self.check()
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_a_path_that_carries_a_number(self):
        for path in ('src/PrepareCap' + '1234EvidenceCommand.php', 'docs/DECISION-cap-' + '1234-scope.md',
                     'docs/cap' + '1234/notes.md'):
            with self.subTest(path=path):
                self.write(path, '')
                result = self.check()
                self.assertEqual(result.returncode, 1, result.stderr)
                self.assertIn(f'{path}: the path carries a ticket number', result.stdout)
                subprocess.run(['git', 'rm', '-q', '--cached', '--', path], cwd=self.repository, check=True)

    def test_only_the_named_exceptions_are_allowed(self):
        receipt = 'docs/screenshot-receipts/cap' + '0100/targeted-authenticated-queue.json'
        self.write(receipt, receipt)
        self.write('scripts/screenshots/prepare-marketplace-gallery.test.mjs', receipt)
        self.write('AGENTS.md', f'ticket IDs (`{NUMBER}`) never appear')
        result = self.check()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        for path, contents in (('scripts/other.mjs', receipt), ('AGENTS.md', 'CAP-' + '5678'),
                               ('scripts/screenshots/prepare-marketplace-gallery.test.mjs', NUMBER),
                               (str(Path(receipt).with_name('another.json')), '')):
            with self.subTest(path=path):
                self.write(path, contents)
                self.assertIn(path + ':', self.check().stdout)

    def test_untracked_files_are_not_checked(self):
        self.write('docs/guide.md', 'clean')
        self.write('docs/local/notes.md', NUMBER, track=False)
        self.assertEqual(self.check().returncode, 0)

    def test_a_number_inside_a_binary_file_is_rejected(self):
        # An image can carry the path it was made from in its metadata.
        self.write('docs/image.png', b'\x89PNG\0' + NUMBER.encode() + b'\0\xff')
        self.assertIn(f'docs/image.png:1: {NUMBER}', self.check().stdout)

    def test_an_ordinary_path_passes(self):
        self.write('src/Capabilities.php', '')
        self.assertEqual(self.check().returncode, 0)

    def test_checking_nothing_is_a_failure(self):
        self.assertEqual(self.check().returncode, 2)

    def test_this_repository_carries_none(self):
        result = subprocess.run(['python3', '-B', str(CHECK)], cwd=ROOT, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_every_pull_request_commit_and_push_runs_the_check(self):
        command = 'python3 -B scripts/check-ticket-references.py'
        workflow = (ROOT / '.github/workflows/code-quality-and-styling.yml').read_text()
        job = re.search(r'\n  content-guards:\n(.*?)(?=\n  [a-z-]+:\n)', workflow, re.DOTALL).group(1)
        self.assertIn(f'run: {command}\n', job)
        hook = (ROOT / '.pre-commit-config.yaml').read_text().split('- id: ticket-references\n')[1].split('- id: ')[0]
        for line in (f'entry: {command}', 'always_run: true', 'stages: [pre-commit, pre-push]'):
            self.assertIn(line, hook)


if __name__ == '__main__':
    unittest.main()
