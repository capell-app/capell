#!/usr/bin/env python3
"""Start every wide check on one commit, then say whether all of them are green on it.

    release-ready.py start <commit>   start what has no green or running run on the commit yet
    release-ready.py wait <commit>    wait for all of them, write the table, exit 1 unless all are green

The checks are the workflow files in .github/ci/release-ready.txt. GitHub starts a workflow on a
branch or a tag, never on a bare commit, so `start` gives the commit a branch of its own and `wait`
removes nothing: the workflow deletes the branch when the checks are done. Every run is counted by
the commit it ran on, so a run of another commit, or of a pull request's merge, is never taken for it.
A commit that main does not contain is refused: a release is made from main.
"""
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time

ROOT = Path(__file__).resolve().parent.parent
LIST = Path(os.environ.get('RELEASE_READY_LIST', ROOT / '.github/ci/release-ready.txt'))
REPOSITORY = os.environ.get('GITHUB_REPOSITORY', 'capell-app/capell')
# One request for each check and round. The token of a workflow has 1,000 an hour for the whole repository.
PAUSE = float(os.environ.get('RELEASE_READY_PAUSE', '120'))
LIMIT = float(os.environ.get('RELEASE_READY_LIMIT', str(100 * 60)))
# A pull request tests its merge with main, not the commit it names.
COUNTED_EVENTS = {'workflow_dispatch', 'schedule', 'push'}
# The run-name of a run somebody started for one cell, one seed or one older release.
PART_ONLY = 'Part only: '


def gh(*arguments):
    return subprocess.run(['gh', *arguments], check=True, capture_output=True, text=True).stdout


def checks():
    lines = (line.strip() for line in LIST.read_text().splitlines())

    return [line for line in lines if line and not line.startswith('#')]


def counts(run, commit):
    if run['head_sha'] != commit or run['event'] not in COUNTED_EVENTS:
        return False
    # A part that is green or still running says nothing about the rest. A part that is red does.
    part = (run.get('display_title') or '').startswith(PART_ONLY)

    return not part or run['conclusion'] not in (None, 'success')


def is_on_main(commit):
    answer = gh('api', f'repos/{REPOSITORY}/compare/main...{commit}?per_page=1')

    return json.loads(answer)['status'] in ('behind', 'identical')


def refuse(commit):
    print(f'::error::{commit} is not on main. A release is made from main.')

    return 1


def newest_run(check, commit):
    """The newest run of the check on this very commit, or None."""
    try:
        answer = gh('api', f'repos/{REPOSITORY}/actions/workflows/{check}/runs?head_sha={commit}&per_page=50')
    except subprocess.CalledProcessError as error:
        if 'HTTP 404' in error.stderr:
            return None
        raise
    runs = [run for run in json.loads(answer)['workflow_runs'] if counts(run, commit)]

    return max(runs, key=lambda run: run['id'], default=None)


def state(run):
    if run is None:
        return 'not started'

    return run['conclusion'] if run['status'] == 'completed' else 'running'


def start(commit):
    if not is_on_main(commit):
        return refuse(commit)

    branch = f'release-ready/{commit}'
    missing = [check for check in checks() if state(newest_run(check, commit)) not in ('success', 'running')]

    if not missing:
        print('Every check has a green or running run on this commit.')
        return 0

    try:
        gh('api', f'repos/{REPOSITORY}/git/refs', '-f', f'ref=refs/heads/{branch}', '-f', f'sha={commit}')
    except subprocess.CalledProcessError as error:
        if 'already exists' not in error.stdout + error.stderr:
            raise

    refused = 0
    for check in missing:
        try:
            gh('workflow', 'run', check, '--repo', REPOSITORY, '--ref', branch)
            print(f'Started {check}')
        except subprocess.CalledProcessError as error:
            refused += 1
            print(f'::error::{check} could not be started: {error.stderr.strip()}')

    return 1 if refused else 0


def table(commit, runs):
    rows = [f'### Checks on `{commit}`', '', '| Check | Result | Run |', '| --- | --- | --- |']
    for check, run in runs.items():
        result = state(run)
        mark = '✅' if result == 'success' else '❌'
        link = f"[{run['id']}]({run['html_url']})" if run else 'none'
        rows.append(f'| {run["name"] if run else check} | {mark} {result} | {link} |')

    return '\n'.join(rows)


def wait(commit):
    end = time.monotonic() + LIMIT
    known = False
    while True:
        try:
            if not known and not is_on_main(commit):
                return refuse(commit)
            known = True
            runs = {check: newest_run(check, commit) for check in checks()}
        except subprocess.CalledProcessError as error:
            if time.monotonic() > end:
                raise
            print(f'GitHub gave no answer, asking again: {error.stderr.strip()}', flush=True)
            time.sleep(PAUSE)
            continue
        open_checks = [check for check, run in runs.items() if state(run) == 'running']
        # A run just started takes a moment to show up in the list.
        unseen = [check for check, run in runs.items() if run is None]
        if not open_checks and (not unseen or time.monotonic() > end - LIMIT + 4 * PAUSE):
            break
        if time.monotonic() > end:
            print(f'::error::Still running after {LIMIT / 60:.0f} minutes: {", ".join(open_checks)}')
            break
        print(f'Waiting for {len(open_checks) + len(unseen)}: {", ".join(open_checks + unseen)}', flush=True)
        time.sleep(PAUSE)

    text = table(commit, runs)
    print(text)
    if summary := os.environ.get('GITHUB_STEP_SUMMARY'):
        with open(summary, 'a') as file:
            file.write(text + '\n')

    red = [check for check, run in runs.items() if state(run) != 'success']
    if not runs or red:
        print(f'::error::Not ready for a release: {", ".join(red) or "the list of checks is empty"}')
        return 1
    print('Every check is green on this commit.')

    return 0


def main(arguments):
    if len(arguments) != 2 or arguments[0] not in ('start', 'wait') or not re.fullmatch(r'[0-9a-f]{40}', arguments[1]):
        print(__doc__, file=sys.stderr)
        return 2

    return {'start': start, 'wait': wait}[arguments[0]](arguments[1])


if __name__ == '__main__':
    raise SystemExit(main(sys.argv[1:]))
