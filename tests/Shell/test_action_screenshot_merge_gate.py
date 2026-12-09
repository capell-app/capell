#!/usr/bin/env python3
"""The required PHP Quality check must fail a change that adds an uncovered custom Filament action.

Core #1513 added ConnectMarketplaceAccountAction to the Marketplace detail page without a
screenshot manifest entry covering the page. No pull request or merge-queue check ran the
action screenshot check, so the gap merged and was only caught by release preflight.
"""
import json
import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / '.github/workflows/code-quality-and-styling.yml'
REQUIRED_JOB = 'quality'
REQUIRED_CHECK = 'PHP Quality (8.4)'
STEP = 'Check custom Filament action screenshot coverage'
UNCOVERED_PAGE = 'packages/marketplace/src/Filament/Pages/MarketplaceExtensionDetailPage.php'


def block(lines, start, indent):
    """The lines after lines[start] that are indented deeper than indent."""
    body = []
    for line in lines[start + 1:]:
        if line.strip() and len(line) - len(line.lstrip()) <= indent:
            break
        body.append(line)
    return body


def required_step():
    lines = WORKFLOW.read_text().splitlines()
    triggers = block(lines, lines.index('on:'), 0)
    job = block(lines, lines.index(f'  {REQUIRED_JOB}:'), 2)
    steps = {}
    current = None
    for line in job:
        named = re.match(r'^      - name: (.+)$', line)
        if named:
            current = named.group(1).strip()
            steps[current] = {}
        elif current and (key := re.match(r'^        (\w[\w-]*): ?(.*)$', line)):
            steps[current][key.group(1)] = key.group(2).strip()
    return triggers, job, steps.get(STEP)


def tracked(*pathspecs):
    output = subprocess.run(
        ['git', 'ls-files', '-z', '--', *pathspecs],
        cwd=ROOT, check=True, capture_output=True, text=True,
    ).stdout
    return [path for path in output.split('\0') if path]


class ActionScreenshotMergeGateTest(unittest.TestCase):
    def test_the_required_check_runs_the_action_screenshot_check_on_every_merge_group(self):
        triggers, job, step = required_step()

        self.assertIn('  merge_group:', triggers)
        self.assertIn('  pull_request:', triggers)
        self.assertIn(f'    name: {REQUIRED_CHECK}', job)
        self.assertIsNotNone(step, f'the {REQUIRED_CHECK} job has no "{STEP}" step')
        self.assertNotIn('if', step, 'the action screenshot step must not be conditional')
        self.assertNotIn('continue-on-error', step, 'the action screenshot step must be able to fail the job')

    def test_the_required_step_fails_the_uncovered_marketplace_action_from_core_1513(self):
        _, _, step = required_step()
        self.assertIsNotNone(step, f'the {REQUIRED_CHECK} job has no "{STEP}" step')

        with tempfile.TemporaryDirectory(prefix='capell-action-gate-') as directory:
            fixture = Path(directory)
            sources = tracked(
                'package.json',
                'scripts/check-filament-action-screenshots.js',
                'scripts/check-filament-action-screenshots.test.js',
                'docs/development/filament-action-screenshot-baseline.json',
                ':(glob)**/docs/screenshots.json',
                ':(glob)packages/*/src/**/Filament/**/*.php',
            )
            for source in sources:
                (fixture / source).parent.mkdir(parents=True, exist_ok=True)
                shutil.copy2(ROOT / source, fixture / source)

            def run_step():
                return subprocess.run(
                    ['bash', '-c', step['run']],
                    cwd=fixture, capture_output=True, text=True,
                    env={**os.environ, 'CAPELL_PACKAGES_REPO': ''},
                )

            covered = run_step()
            self.assertEqual(covered.returncode, 0, covered.stdout + covered.stderr)

            # The state #1513 merged: the page carries the action and no manifest entry covers it.
            manifest_path = fixture / 'packages/marketplace/docs/screenshots.json'
            manifest = json.loads(manifest_path.read_text())
            for entry in manifest['entries']:
                entry['covers'] = [path for path in entry.get('covers', []) if path != UNCOVERED_PAGE]
            manifest_path.write_text(json.dumps(manifest))

            uncovered = run_step()
            self.assertNotEqual(uncovered.returncode, 0, uncovered.stdout + uncovered.stderr)
            self.assertIn(f'current:{UNCOVERED_PAGE} (ConnectMarketplaceAccountAction', uncovered.stderr)


    def test_the_commit_hook_runs_the_action_screenshot_check_on_admin_sources_and_manifests(self):
        # Core #1722 added an Open report action to ReportsPage; no local hook ran this check, so the gap
        # first failed Content guards and PHP Quality after the push (2026-12-09).
        config = (ROOT / '.pre-commit-config.yaml').read_text()
        hook = re.search(r'- id: filament-action-screenshots\n((?:\s+\w[^\n]*\n)+)', config)
        self.assertIsNotNone(hook, 'no commit hook runs the action screenshot check')
        body = hook.group(1)
        self.assertIn('scripts/check-filament-action-screenshots.js', body)
        self.assertIn('pass_filenames: false', body)
        self.assertIn('stages: [pre-commit]', body)
        pattern = re.compile(re.search(r'files: ([^\n]+)', body).group(1).strip())
        for path in ('packages/admin/src/Filament/Pages/Reports/ReportsPage.php', UNCOVERED_PAGE,
                     'packages/admin/docs/screenshots.json', 'docs/screenshots.json'):
            self.assertTrue(pattern.search(path), path)
        self.assertFalse(pattern.search('packages/admin/tests/Feature/Reports/ReportsPageTest.php'))

if __name__ == '__main__':
    unittest.main()
