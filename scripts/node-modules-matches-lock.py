#!/usr/bin/env python3
"""Exit 0 when node_modules/.package-lock.json agrees with package-lock.json, 1 when it does not.

The rule is the one scripts/hooks/pre-commit.py applies before a commit: every installed
entry must exist in the lock with the same version, resolved, integrity and link. Prints
the first differing entry. Exits 0 when either file is absent, since there is nothing to compare.
"""
import json
import sys
from pathlib import Path

FIELDS = ('version', 'resolved', 'integrity', 'link')


def first_mismatch(root: Path):
    lock = root / 'package-lock.json'
    installed = root / 'node_modules' / '.package-lock.json'
    if not lock.is_file() or not installed.is_file():
        return None
    expected = json.loads(lock.read_text())['packages']
    for name, package in json.loads(installed.read_text())['packages'].items():
        if name not in expected or any(package.get(f) != expected[name].get(f) for f in FIELDS):
            return name
    return None


if __name__ == '__main__':
    name = first_mismatch(Path(sys.argv[1] if len(sys.argv) > 1 else '.'))
    if name is not None:
        print(name)
    raise SystemExit(0 if name is None else 1)
