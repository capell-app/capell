"""Refuse a Core pull request that adds a package migration without an App pull request that publishes it.

The App carries a byte-identical copy of every Capell package migration in its `database/migrations`, with its schema
dump and `mysql-schema-state.json` regenerated, and its pre-push invariants refuse every push while a Core migration has
no copy. When Core #1603 merged a new migration before the App had its copy, every App push was refused until App #2867
published it. So a Core pull request that adds a migration must name the App pull request that publishes it, opened with
the App's `scripts/publish-core-migrations.sh <core-ref>`, and that App pull request must carry a copy of each new file.

    app-migration-publish-guard.py --pr NUMBER                 before ready-to-merge: reads both pull requests with gh
    app-migration-publish-guard.py --base REF --body-file F    CI: the change since its merge base, the body in F

Only `--pr` reads the App pull request (CI has no token for the private App repository), so it also checks that the
App pull request is open or merged and that it adds `database/migrations/<name>` for every new migration.
"""

from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
from pathlib import Path

CORE_REPOSITORY = "capell-app/capell"
APP_REPOSITORY = "capell-app/capell-app"
MIGRATION_PATH = re.compile(r"^packages/[^/]+/database/migrations/[^/]+\.php$")
APP_LINK = re.compile(
    r"(?:https://github\.com/capell-app/capell-app/pull/|capell-app/capell-app#)(\d+)\b"
)
PUBLISH_COMMAND = "scripts/publish-core-migrations.sh <this branch or commit>"


def added_migrations(name_status: str) -> list[str]:
    """The paths of migrations added in `git diff --name-status --no-renames` output."""
    found = []
    for line in name_status.splitlines():
        status, _, path = line.partition("\t")
        if status[:1] == "A" and MIGRATION_PATH.match(path):
            found.append(path)
    return found


def app_pull_requests(body: str) -> list[int]:
    return sorted({int(number) for number in APP_LINK.findall(body or "")})


def refusal(migrations: list[str], reason: str) -> str:
    names = "\n".join(f"  {path}" for path in migrations)
    return (
        f"Refused: this change adds Capell package migrations, and {reason}.\n{names}\n"
        "The App must publish each one (a byte-identical copy, the schema dump and mysql-schema-state.json) or every "
        "App push is refused once this merges. In the App checkout run\n"
        f"  {PUBLISH_COMMAND}\n"
        f"open that App pull request, and name it in this pull request's body as {APP_REPOSITORY}#<number>."
    )


def check(migrations: list[str], body: str, app_files: dict[int, tuple[str, list[str]]] | None) -> str | None:
    """None when the change may merge, otherwise the refusal. app_files maps each linked App PR to (state, files)."""
    if not migrations:
        return None
    linked = app_pull_requests(body)
    if not linked:
        return refusal(migrations, "its body names no App pull request that publishes them")
    if app_files is None:
        return None
    published: set[str] = set()
    for number in linked:
        state, files = app_files[number]
        if state not in ("OPEN", "MERGED"):
            continue
        published.update(Path(path).name for path in files if path.startswith("database/migrations/"))
    missing = [path for path in migrations if Path(path).name not in published]
    if missing:
        listed = ", ".join(f"#{number}" for number in linked)
        return refusal(missing, f"no open or merged App pull request it names ({listed}) adds a copy of these")
    return None


def gh_json(*arguments: str) -> dict:
    return json.loads(subprocess.run(("gh", *arguments), capture_output=True, text=True, check=True).stdout)


def from_pull_request(number: int) -> str | None:
    body = gh_json("pr", "view", str(number), "--repo", CORE_REPOSITORY, "--json", "body")["body"]
    pages = gh_json("api", "--paginate", "--slurp", f"repos/{CORE_REPOSITORY}/pulls/{number}/files")
    migrations = [entry["filename"] for page in pages for entry in page
                  if entry["status"] == "added" and MIGRATION_PATH.match(entry["filename"])]
    app_files = {}
    for linked in app_pull_requests(body) if migrations else []:
        app = gh_json("pr", "view", str(linked), "--repo", APP_REPOSITORY, "--json", "state,files")
        app_files[linked] = (app["state"], [entry["path"] for entry in app["files"]])
    return check(migrations, body, app_files)


def from_range(base: str, body: str) -> str | None:
    merge_base = subprocess.run(("git", "merge-base", base, "HEAD"), capture_output=True, text=True, check=True).stdout.strip()
    diff = subprocess.run(("git", "diff", "--name-status", "--no-renames", merge_base, "HEAD"),
                          capture_output=True, text=True, check=True).stdout
    return check(added_migrations(diff), body, None)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--pr", type=int)
    parser.add_argument("--base")
    parser.add_argument("--body-file")
    arguments = parser.parse_args(argv)
    if arguments.pr is not None:
        message = from_pull_request(arguments.pr)
    elif arguments.base:
        body = Path(arguments.body_file).read_text() if arguments.body_file else ""
        message = from_range(arguments.base, body)
    else:
        parser.error("pass --pr NUMBER, or --base REF with --body-file")
    if message:
        print(message, file=sys.stderr)
        return 1
    print("app-migration-publish-guard: no new package migration lacks an App publish pull request.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
