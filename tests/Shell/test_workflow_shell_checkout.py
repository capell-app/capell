#!/usr/bin/env python3
"""A workflow job that runs a tests/Shell script must check out the pull request merge ref.

A head-pinned checkout (ref: ...pull_request.head.sha) runs the script from the PR branch alone, so a branch
that predates a script main added fails with "No such file" (#1737 and #1741 failed this way on the Content guards job).
"""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
WORKFLOWS = ROOT / ".github" / "workflows"
PINNED = re.compile(r"^\s*ref:\s*.*(pull_request\.head\.(sha|ref)|github\.head_ref)", re.M)


def jobs(text):
    """Yield (name, body) for each job under the top-level jobs: key, split on two-space-indented keys."""
    _, _, rest = ("\n" + text).partition("\njobs:\n")
    parts = re.split(r"^  ([A-Za-z0-9_-]+):\s*$", rest, flags=re.M)
    for index in range(1, len(parts), 2):
        yield parts[index], parts[index + 1]


def head_pinned_shell_jobs(text):
    found = []
    for name, body in jobs(text):
        if PINNED.search(body) and "tests/Shell/" in body:
            found.append(name)
    return found


class WorkflowShellCheckoutTest(unittest.TestCase):
    def test_no_workflow_runs_tests_shell_from_a_head_pinned_checkout(self):
        offenders = {}
        for workflow in sorted(WORKFLOWS.glob("*.yml")):
            names = head_pinned_shell_jobs(workflow.read_text())
            if names:
                offenders[workflow.name] = names
        self.assertEqual({}, offenders, "check out the pull request merge ref (omit ref:) so tests/Shell scripts come from main plus the PR")

    def test_detects_a_head_pinned_job(self):
        sample = "jobs:\n  guards:\n    steps:\n      - uses: actions/checkout@x\n        with:\n          ref: ${{ github.event.pull_request.head.sha || github.sha }}\n      - run: bash tests/Shell/a.sh\n  other:\n    steps:\n      - run: bash tests/Shell/b.sh\n"
        self.assertEqual(["guards"], head_pinned_shell_jobs(sample))


if __name__ == "__main__":
    unittest.main()
