"""Refuse edits to package migrations that a Capell release has already shipped.

An install records each migration by file name and never runs it again, so an edit to a migration
it has already run never reaches it: the code then expects the edited schema and the install keeps
the old one, while a fresh install gets the new one. Installed sites drift apart from fresh ones,
and the App's published copy of the migration has to follow the edit by hand. Change the schema
with a new, forward migration instead, safe on databases that ran either version.

    migration-edit-guard.py --staged           the pre-commit hook: staged changes
    migration-edit-guard.py [--base REF]       CI: the change since its merge base with REF

A migration is shipped once any release tag (v*) carries it. Modified, deleted and retyped shipped
migrations and settings migrations are refused; new files are fine, and a migration no release has
carried yet may still be edited.
"""

from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

MIGRATION_PATH = re.compile(r"^packages/[^/]+/database/(migrations|settings)/[^/]+\.php$")
RELEASE_TAGS = "v*"


def git(checkout: Path, *arguments: str, check: bool = True) -> subprocess.CompletedProcess[str]:
    return subprocess.run(("git", "-C", str(checkout), *arguments), capture_output=True, text=True, check=check)


def changed_migrations(name_status: str) -> list[tuple[str, str]]:
    """(status, path) for each modified, deleted or retyped migration in `--name-status --no-renames` output."""
    found = []
    for line in name_status.splitlines():
        status, _, path = line.partition("\t")
        if status[:1] in ("M", "D", "T") and MIGRATION_PATH.match(path):
            found.append((status[:1], path))
    return found


def shipped(checkout: Path, path: str) -> bool:
    """Whether a commit any release tag reaches added this path."""
    added = git(checkout, "log", f"--tags={RELEASE_TAGS}", "--diff-filter=A", "--format=%H", "-1", "--", path)
    return bool(added.stdout.strip())


def has_release_tags(checkout: Path) -> bool:
    return bool(git(checkout, "tag", "--list", RELEASE_TAGS).stdout.strip())


def changes(checkout: Path, base: str, staged: bool) -> list[tuple[str, str]]:
    if staged:
        # While a merge is being committed, the index differs from HEAD by everything the merged
        # branch brought in, so compare with the base ref: only this branch's own changes count.
        merging = git(checkout, "rev-parse", "--verify", "--quiet", "MERGE_HEAD", check=False).returncode == 0
        reference = (base,) if merging else ()
        diff = git(checkout, "diff", "--cached", "--name-status", "--no-renames", *reference).stdout
    else:
        merge_base = git(checkout, "merge-base", base, "HEAD").stdout.strip()
        diff = git(checkout, "diff", "--name-status", "--no-renames", merge_base).stdout
    return changed_migrations(diff)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--base", default="origin/main")
    parser.add_argument("--staged", action="store_true")
    parser.add_argument("--checkout", type=Path, default=Path.cwd())
    options = parser.parse_args(argv)
    if git(options.checkout, "rev-parse", "--verify", "--quiet", options.base + "^{commit}", check=False).returncode != 0:
        print(f"migration edit guard: base {options.base} not found; fetch it first", file=sys.stderr)
        return 2
    found = changes(options.checkout, options.base, options.staged)
    if not found:
        print("migration edit guard: no existing migration is changed")
        return 0
    if not has_release_tags(options.checkout):
        # Without tags nothing can be shown unshipped, so every edit is refused rather than admitted.
        print(f"migration edit guard: no {RELEASE_TAGS} release tags in this clone, so no edited migration can be shown "
              "unshipped; fetch the tags (git fetch --tags origin) and run it again.", file=sys.stderr)
        return 1
    words = {"M": "edited", "D": "deleted", "T": "retyped"}
    refused = [(status, path) for status, path in found if shipped(options.checkout, path)]
    if not refused:
        print("migration edit guard: only migrations no release has shipped are changed")
        return 0
    for status, path in refused:
        print(f"REFUSED {path}: {words[status]}, but a release has already shipped it", file=sys.stderr)
    print("Installs that ran these migrations will never run them again, so the change would reach only fresh "
          "installs. Restore them (git checkout " + options.base + " -- <path>) and add a new migration that "
          "changes the schema forward, safe on a database that ran either version.", file=sys.stderr)
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
