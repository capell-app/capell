#!/usr/bin/env python3
"""Exit 0 when node_modules/ agrees with package-lock.json, 1 when it does not.

The rule is the one scripts/hooks/pre-commit.py applies before a commit: every installed
entry in node_modules/.package-lock.json must exist in the lock with the same version,
resolved, integrity and link, and the hook's `npm ls` refuses a locked package that is not
installed. Optional packages (optional or devOptional) are skipped in that second direction,
because npm leaves out the ones built for other platforms. Prints the first differing entry. Exits 0 when there
is no package-lock.json or no node_modules/, since there is nothing to compare.
"""
import json
import sys
from pathlib import Path

FIELDS = ('version', 'resolved', 'integrity', 'link')


def first_mismatch(root: Path):
    lock = root / 'package-lock.json'
    installed = root / 'node_modules' / '.package-lock.json'
    if not lock.is_file() or not (root / 'node_modules').is_dir():
        return None
    if not installed.is_file():
        return 'node_modules/.package-lock.json (missing)'
    try:
        expected = json.loads(lock.read_text())['packages']
        actual = json.loads(installed.read_text())['packages']
    except (ValueError, KeyError, TypeError):
        return 'package-lock.json or node_modules/.package-lock.json (unreadable)'
    for name, package in actual.items():
        if name not in expected or any(package.get(f) != expected[name].get(f) for f in FIELDS):
            return name
    for name, package in expected.items():
        if name and name not in actual and not (package.get('optional') or package.get('devOptional')):
            return name
    return None


if __name__ == '__main__':
    name = first_mismatch(Path(sys.argv[1] if len(sys.argv) > 1 else '.'))
    if name is not None:
        print(name)
    raise SystemExit(0 if name is None else 1)
