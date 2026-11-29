"""Refuse edits to package migrations that a Capell release has already shipped.

An install records each migration by file name and never runs it again, so an edit to a migration
it has already run never reaches it: the code then expects the edited schema and the install keeps
the old one, while a fresh install gets the new one. Installed sites drift apart from fresh ones,
and the App's published copy of the migration has to follow the edit by hand. Change the schema
with a new, forward migration instead, safe on databases that ran either version.

    migration-edit-guard.py --staged           the pre-commit hook: staged changes
    migration-edit-guard.py [--base REF]       CI: the change since its merge base with REF

Inside the snapshot the pre-commit runner checks, which shares the caller's objects but has no refs,
the base, the release tags and MERGE_HEAD are resolved in the caller's repository
(CAPELL_PRE_COMMIT_SOURCE); the diff is still taken in the snapshot.

A migration is shipped once any release tag's (v*) tree carries it. Modified, deleted and retyped shipped
migrations and settings migrations are refused; new files are fine, and a migration no release has
carried yet may still be edited.
"""

from __future__ import annotations

import argparse
import os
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


def release_tags(refs: Path) -> list[str]:
    """The object names of the release tags, resolved where the refs live."""
    return git(refs, "for-each-ref", "--format=%(objectname)", f"refs/tags/{RELEASE_TAGS}").stdout.split()


def batch_check(checkout: Path, specs: list[str]) -> list[bool]:
    """Whether each object spec exists in the checkout, from one git cat-file."""
    if not specs:
        return []
    answers = subprocess.run(("git", "-C", str(checkout), "cat-file", "--batch-check"), input="\n".join(specs) + "\n",
                             capture_output=True, text=True, check=True).stdout.splitlines()
    if len(answers) != len(specs):
        raise RuntimeError(f"git cat-file answered {len(answers)} of {len(specs)} queries")
    return [not answer.endswith(" missing") for answer in answers]


def shipped(checkout: Path, tags: list[str], paths: list[str]) -> set[str]:
    """The paths a release tag's tree carries.

    A path some tag reaches only through history (added, then removed before that release, then
    added again since) never shipped, so the question is asked of each tag's tree.
    """
    queries = [(path, f"{tag}:{path}") for path in paths for tag in tags]
    found = batch_check(checkout, [spec for _, spec in queries])
    return {path for (path, _), exists in zip(queries, found) if exists}


def merging(refs: Path) -> bool:
    return git(refs, "rev-parse", "--verify", "--quiet", "MERGE_HEAD", check=False).returncode == 0


def changes(checkout: Path, refs: Path, base: str, staged: bool) -> list[tuple[str, str]]:
    if staged:
        # While a merge is being committed, the index differs from HEAD by everything the merged
        # branch brought in, so compare with the base ref: only this branch's own changes count.
        reference = (base,) if merging(refs) else ()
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
    refs = Path(os.environ.get("CAPELL_PRE_COMMIT_SOURCE") or options.checkout)
    if options.staged and not merging(refs):
        # An ordinary commit is compared with HEAD, so one that changes no migration needs neither the
        # base nor the tags: the hook runs on every commit, including in a clone without origin/main.
        if not changed_migrations(git(options.checkout, "diff", "--cached", "--name-status", "--no-renames").stdout):
            print("migration edit guard: no existing migration is changed")
            return 0
    resolved = git(refs, "rev-parse", "--verify", "--quiet", options.base + "^{commit}", check=False)
    if resolved.returncode != 0:
        print(f"migration edit guard: base {options.base} not found in {refs}; fetch it first", file=sys.stderr)
        return 2
    base = resolved.stdout.strip()
    if not all(batch_check(options.checkout, [base])):
        print(f"migration edit guard: base {options.base} resolves in {refs} but cannot be read in {options.checkout}", file=sys.stderr)
        return 2
    found = changes(options.checkout, refs, base, options.staged)
    if not found:
        print("migration edit guard: no existing migration is changed")
        return 0
    tags = release_tags(refs)
    if not tags:
        # Without tags nothing can be shown unshipped, so every edit is refused rather than admitted.
        print(f"migration edit guard: no {RELEASE_TAGS} release tags in this clone, so no edited migration can be shown "
              "unshipped; fetch the tags (git fetch --tags origin) and run it again.", file=sys.stderr)
        return 1
    if not all(batch_check(options.checkout, tags)):
        # A tag this checkout cannot read would make its migrations look unshipped.
        print(f"migration edit guard: the release tags in {refs} cannot be read in {options.checkout}, so no edited "
              "migration can be shown unshipped.", file=sys.stderr)
        return 1
    words = {"M": "edited", "D": "deleted", "T": "retyped"}
    carried = shipped(options.checkout, tags, [path for _, path in found])
    refused = [(status, path) for status, path in found if path in carried]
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
