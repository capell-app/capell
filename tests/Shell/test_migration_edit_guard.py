"""Editing a package migration a release has shipped must be refused; new and unreleased ones may change."""
from __future__ import annotations

import contextlib
import importlib.util
import io
import subprocess
import tempfile
import unittest
from pathlib import Path

GUARD = Path(__file__).resolve().parents[2] / "scripts/guards/migration-edit-guard.py"
specification = importlib.util.spec_from_file_location("migration_edit_guard", GUARD)
assert specification is not None and specification.loader is not None
guard_module = importlib.util.module_from_spec(specification)
specification.loader.exec_module(guard_module)


def git(root: Path, *arguments: str) -> None:
    subprocess.run(("git", "-C", str(root), *arguments), check=True, capture_output=True)


class MigrationEditGuardTest(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = tempfile.TemporaryDirectory()
        self.root = Path(self.directory.name)
        git(self.root, "init", "-q", "-b", "main")
        git(self.root, "config", "user.email", "test@example.invalid")
        git(self.root, "config", "user.name", "Test")
        migrations = self.root / "packages/admin/database/migrations"
        migrations.mkdir(parents=True)
        (self.root / "packages/admin/database/settings").mkdir()
        self.shipped = migrations / "2026_11_15_000001_create_admin_permission_default_grants_table.php"
        self.shipped.write_text("$table->unique(['permission', 'guard_name']);\n")
        self.setting = self.root / "packages/admin/database/settings/2026_05_10_190834_01_add_admin_settings.php"
        self.setting.write_text("$this->migrator->add('admin.name', 'Capell');\n")
        git(self.root, "add", ".")
        git(self.root, "commit", "-q", "-m", "release")
        git(self.root, "tag", "v1.0.82")
        self.unreleased = migrations / "2026_11_28_000001_create_admin_login_links_table.php"
        self.unreleased.write_text("$table->id();\n")
        git(self.root, "add", ".")
        git(self.root, "commit", "-q", "-m", "after the release")
        git(self.root, "checkout", "-q", "-b", "feature")

    def tearDown(self) -> None:
        self.directory.cleanup()

    def guard(self, *arguments: str) -> tuple[int, str]:
        output = io.StringIO()
        with contextlib.redirect_stdout(output), contextlib.redirect_stderr(output):
            status = guard_module.main(["--base", "main", "--checkout", str(self.root), *arguments])
        return status, output.getvalue()

    def assert_both_modes(self, expected: int, text: str) -> None:
        status, output = self.guard("--staged")
        self.assertEqual(status, expected, output)
        self.assertIn(text, output)
        git(self.root, "commit", "-q", "-m", "change")
        status, output = self.guard()
        self.assertEqual(status, expected, output)
        self.assertIn(text, output)

    def test_editing_a_shipped_migration_is_refused(self) -> None:
        self.shipped.write_text("$table->unique(['permission', 'guard_name'], 'renamed');\n")
        git(self.root, "add", ".")
        self.assert_both_modes(1, "REFUSED packages/admin/database/migrations/2026_11_15_000001_create_admin_permission_default_grants_table.php: edited, but a release has already shipped it")

    def test_editing_a_shipped_settings_migration_is_refused(self) -> None:
        self.setting.write_text("$this->migrator->add('admin.name', 'Renamed');\n")
        git(self.root, "add", ".")
        self.assert_both_modes(1, "edited, but a release has already shipped it")

    def test_deleting_a_shipped_migration_is_refused(self) -> None:
        git(self.root, "rm", "-q", str(self.shipped))
        self.assert_both_modes(1, "deleted, but a release has already shipped it")

    def test_a_shipped_migration_renamed_is_refused(self) -> None:
        git(self.root, "mv", str(self.shipped), str(self.shipped.with_name("2026_11_29_000001_create_grants.php")))
        self.assert_both_modes(1, "deleted, but a release has already shipped it")

    def test_editing_a_migration_no_release_carried_is_allowed(self) -> None:
        self.unreleased.write_text("$table->id();\n$table->string('token');\n")
        git(self.root, "add", ".")
        self.assert_both_modes(0, "only migrations no release has shipped are changed")

    def test_a_new_forward_migration_is_allowed(self) -> None:
        (self.shipped.parent / "2026_11_29_000002_rename_grants_unique_index.php").write_text("forward\n")
        git(self.root, "add", ".")
        self.assert_both_modes(0, "no existing migration is changed")

    def test_a_clone_without_release_tags_refuses_rather_than_admits(self) -> None:
        git(self.root, "tag", "-d", "v1.0.82")
        self.unreleased.write_text("$table->id();\n$table->string('token');\n")
        git(self.root, "add", ".")
        self.assert_both_modes(1, "no v* release tags in this clone")

    def test_merging_main_that_edited_a_migration_is_not_blamed_on_the_branch(self) -> None:
        git(self.root, "checkout", "-q", "main")
        self.shipped.write_text("$table->unique(['permission', 'guard_name'], 'main');\n")
        git(self.root, "commit", "-qam", "main edits the migration")
        git(self.root, "checkout", "-q", "feature")
        (self.shipped.parent / "2026_11_29_000002_forward.php").write_text("forward\n")
        git(self.root, "add", ".")
        git(self.root, "commit", "-q", "-m", "forward")
        git(self.root, "merge", "-q", "--no-commit", "--no-ff", "main")
        self.assertEqual(self.guard("--staged")[0], 0)


if __name__ == "__main__":
    unittest.main()
