#!/usr/bin/env python3
"""Fail when a tracked file, or its path, carries an internal ticket number.

This repository is public, and a ticket number means nothing to a reader without the private ledger. The
check reads every tracked file, so it takes no file list and a commit cannot hide one in a file it skipped.
The commit and push hooks run it, and so does the Content guards job, which runs on every pull request:
a documentation-only change starts no PHP test.

Usage: python3 -B scripts/check-ticket-references.py
"""
from pathlib import Path
import re
import subprocess
import sys

# A number on its own word, with or without a separator, or inside a camel-case or snake-case name.
TEXT = re.compile(rb'(?:(?<![A-Za-z])[Cc][Aa][Pp]|(?<=[a-z])Cap)[-_]?[0-9]{3,}')
PATH = re.compile(rb'cap[-_]?[0-9]{3,}', re.IGNORECASE)

# Generated screenshot evidence sits in a folder named after a ticket and records that path. It is never
# edited by hand, so these exact files are allowed, and the one test that reads them may name the folder.
RECEIPTS = b'docs/screenshot-receipts/cap' + b'0100/'
ALLOWED_FILES = frozenset({
    RECEIPTS + b'full-authenticated-queue.json',
    RECEIPTS + b'targeted-authenticated-queue.json',
})
ALLOWED_TEXT = {
    b'scripts/screenshots/prepare-marketplace-gallery.test.mjs': RECEIPTS,
    # The rule itself shows what a ticket number looks like.
    b'AGENTS.md': b'(`CAP-' + b'1234`)',
}


def violations(path, contents):
    """Each problem in one file: its path, and every line that carries a number."""
    if path in ALLOWED_FILES:
        return []
    name = path.decode(errors='replace')
    found = [f'{name}: the path carries a ticket number'] if PATH.search(path) else []
    # Images and other binary files hold no text to read.
    if b'\0' in contents:
        return found
    if path in ALLOWED_TEXT:
        contents = contents.replace(ALLOWED_TEXT[path], b'')
    if not TEXT.search(contents):
        return found
    return found + [f'{name}:{number}: {match.group().decode()}'
                    for number, line in enumerate(contents.splitlines(), 1) for match in TEXT.finditer(line)]


def tracked_files(root):
    listing = subprocess.run(['git', 'ls-files', '-z'], cwd=root, check=True, capture_output=True).stdout
    return [path for path in listing.split(b'\0') if path]


def main():
    root = Path(subprocess.run(['git', 'rev-parse', '--show-toplevel'], check=True, capture_output=True,
                               text=True).stdout.rstrip('\n'))
    files = tracked_files(root)
    if not files:
        print('check-ticket-references: git lists no tracked files, so nothing was checked.', file=sys.stderr)
        return 2
    found = []
    for path in files:
        file = root / path.decode(errors='surrogateescape')
        # A link's target is checked under its own path; a file deleted but not yet staged has no contents.
        found += violations(path, file.read_bytes() if file.is_file() and not file.is_symlink() else b'')
    if found:
        print('\n'.join(found))
        print('\nThis repository is public: say what the change is about in plain words instead of a ticket number.')
        return 1
    print(f'No ticket numbers in {len(files)} tracked files.')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
