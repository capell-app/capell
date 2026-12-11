#!/usr/bin/env python3
"""Every check the required PHP Quality (8.4) job runs must also run before a push, or say why it cannot.

Two Core PRs on 2026-12-11 (#1830, #1835) passed every local gate, then failed the hosted job on a check:* script
(once check:test-weak-assertions) that no local hook ran. A check counts as local when a commit or push hook
runs its composer script or the command behind it.
"""
import json
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / '.github/workflows/code-quality-and-styling.yml'
JOB = 'PHP Quality (8.4)'

# Checks the job runs that stay hosted only, each with the reason no local hook runs it.
HOSTED_ONLY = {
    'scripts/check-sibling-floor-constraints.php':
        'because it reads the release tags, and the isolated snapshot a push is checked in has none',
}


def job_commands(workflow):
    """The run: lines of the job named JOB, joined across folded and literal blocks."""
    text = workflow.read_text()
    start = text.index(f'name: {JOB}')
    following = re.search(r'\n  [A-Za-z0-9_-]+:\n', text[start:])
    return text[start:start + following.start()] if following else text[start:]


def required_checks(workflow):
    body = job_commands(workflow)
    checks = set(re.findall(r'composer (?:run )?(check:[a-z0-9-]+)', body))
    checks |= set(re.findall(r'php (scripts/check-[a-z0-9-]+\.php)', body))
    return checks


def local_gate_text(root):
    """The hook configuration plus every repository script its entries name."""
    config = (root / '.pre-commit-config.yaml').read_text()
    parts = [config]
    for path in sorted(set(re.findall(r'((?:scripts|\.pre-commit)/[A-Za-z0-9_./-]+\.(?:sh|py|php))', config))):
        if (root / path).is_file():
            parts.append((root / path).read_text())
    return '\n'.join(parts)


def command_for(check, scripts):
    command = scripts.get(check, check)
    if isinstance(command, list):
        command = ' '.join(command)
    return command.replace('@php ', 'php ')


def uncovered(root, workflow=WORKFLOW, hosted_only=None):
    hosted_only = HOSTED_ONLY if hosted_only is None else hosted_only
    scripts = json.loads((root / 'composer.json').read_text())['scripts']
    gate = local_gate_text(root)
    missing = []
    for check in sorted(required_checks(workflow)):
        if check in hosted_only:
            continue
        command = command_for(check, scripts)
        script = re.search(r'scripts/[A-Za-z0-9_./-]+\.php', command)
        # Only a command counts: a script name mentioned in a list or comment runs nothing.
        runs = [command, f'composer run {check}', f'composer {check}']
        if script:
            runs.append(f'php {script.group(0)}')
        if any(re.search(re.escape(run) + r'(?![A-Za-z0-9_.-])', gate) for run in runs):
            continue
        missing.append(f'{check} ({command})')
    return missing


class PhpQualityLocalParityTest(unittest.TestCase):
    def test_the_job_still_runs_checks(self):
        self.assertIn('check:test-weak-assertions', required_checks(WORKFLOW))

    def test_every_hosted_check_runs_locally_or_says_why_not(self):
        self.assertEqual(uncovered(ROOT), [],
                         f'{JOB} runs these but no commit or push hook does: add them to '
                         'scripts/guards/pre-push-quality-checks.sh, or to HOSTED_ONLY with the reason')

    def test_hosted_only_entries_give_a_reason_and_are_still_in_the_job(self):
        checks = required_checks(WORKFLOW)
        for check, reason in HOSTED_ONLY.items():
            self.assertIn(check, checks, f'{check} is no longer in {JOB}; drop it from HOSTED_ONLY')
            self.assertTrue(reason.startswith('because '), f'{check} needs a reason starting "because "')


if __name__ == '__main__':
    unittest.main()
