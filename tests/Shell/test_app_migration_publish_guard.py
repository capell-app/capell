"""A Core change that adds a package migration must name the App pull request that publishes it (Core #1603)."""
from __future__ import annotations

import contextlib
import importlib.util
import io
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

GUARD = Path(__file__).resolve().parents[2] / "scripts/guards/app-migration-publish-guard.py"
specification = importlib.util.spec_from_file_location("app_migration_publish_guard", GUARD)
assert specification is not None and specification.loader is not None
guard = importlib.util.module_from_spec(specification)
specification.loader.exec_module(guard)

MIGRATION = "packages/core/database/migrations/2026_12_02_000010_add_first_sign_in_columns_to_users_table.php"


def git(root: Path, *arguments: str) -> None:
    subprocess.run(("git", "-C", str(root), *arguments), check=True, capture_output=True)


class AppMigrationPublishGuardTest(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = tempfile.TemporaryDirectory()
        self.root = Path(self.directory.name)
        git(self.root, "init", "-q", "-b", "main")
        git(self.root, "config", "user.email", "test@example.invalid")
        git(self.root, "config", "user.name", "Test")
        (self.root / "README.md").write_text("core\n")
        git(self.root, "add", ".")
        git(self.root, "commit", "-q", "-m", "base")
        git(self.root, "checkout", "-q", "-b", "change")
        (self.root / MIGRATION).parent.mkdir(parents=True)
        (self.root / MIGRATION).write_text("<?php // first_signed_in_at\n")
        git(self.root, "add", ".")
        git(self.root, "commit", "-q", "-m", "add migration")

    def tearDown(self) -> None:
        self.directory.cleanup()

    def run_range(self, body: str) -> tuple[int, str]:
        body_file = self.root / ".body"
        body_file.write_text(body)
        stderr = io.StringIO()
        previous = os.getcwd()
        os.chdir(self.root)
        try:
            with contextlib.redirect_stderr(stderr), contextlib.redirect_stdout(io.StringIO()):
                code = guard.main(["--base", "main", "--body-file", str(body_file)])
        finally:
            os.chdir(previous)
        return code, stderr.getvalue()

    def test_a_new_core_migration_with_no_app_pull_request_is_refused(self) -> None:
        code, stderr = self.run_range("## Problem\nAdds first sign-in columns.\n")
        self.assertEqual(code, 1)
        self.assertIn(MIGRATION, stderr)
        self.assertIn("scripts/publish-core-migrations.sh", stderr)

    def test_a_new_core_migration_naming_its_app_pull_request_passes(self) -> None:
        self.assertEqual(self.run_range("Published by capell-app/capell-app#2867.\n")[0], 0)
        self.assertEqual(self.run_range("https://github.com/capell-app/capell-app/pull/2867\n")[0], 0)

    def test_a_change_without_new_migrations_needs_no_app_pull_request(self) -> None:
        git(self.root, "checkout", "-q", "main")
        (self.root / "README.md").write_text("changed\n")
        git(self.root, "commit", "-q", "-am", "docs")
        git(self.root, "checkout", "-q", "-b", "docs-only")
        self.assertEqual(self.run_range("")[0], 0)

    def test_the_named_app_pull_request_must_add_a_copy_of_each_new_migration(self) -> None:
        body = "capell-app/capell-app#2853"
        unrelated = {2853: ("OPEN", ["app/Models/User.php"])}
        self.assertIn(MIGRATION, guard.check([MIGRATION], body, unrelated) or "")
        closed = {2853: ("CLOSED", ["database/migrations/" + Path(MIGRATION).name])}
        self.assertIsNotNone(guard.check([MIGRATION], body, closed))
        published = {2853: ("MERGED", ["database/migrations/" + Path(MIGRATION).name, "database/schema/mysql-schema.sql"])}
        self.assertIsNone(guard.check([MIGRATION], body, published))


if __name__ == "__main__":
    unittest.main()
