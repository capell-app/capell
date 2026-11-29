"""Editing a package migration a release has shipped must be refused; new and unreleased ones may change."""
from __future__ import annotations

import contextlib
import importlib.util
import io
import os
import subprocess
import tempfile
import unittest
from unittest import mock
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
        # Run as a hook through the runner, the caller's environment carries the snapshot's source.
        with mock.patch.dict("os.environ"), contextlib.redirect_stdout(output), contextlib.redirect_stderr(output):
            os.environ.pop("CAPELL_PRE_COMMIT_SOURCE", None)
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

    def test_a_path_removed_before_any_release_and_added_again_is_not_shipped(self) -> None:
        git(self.root, "checkout", "-q", "main")
        again = self.shipped.parent / "2026_11_20_000001_create_admin_sessions_table.php"
        again.write_text("$table->id();\n")
        git(self.root, "add", ".")
        git(self.root, "commit", "-q", "-m", "add")
        git(self.root, "rm", "-q", str(again))
        git(self.root, "commit", "-q", "-m", "remove before the release")
        git(self.root, "tag", "v1.0.83")
        again.write_text("$table->id();\n")
        git(self.root, "add", ".")
        git(self.root, "commit", "-q", "-m", "add again after the release")
        git(self.root, "checkout", "-q", "-b", "edit-again")
        again.write_text("$table->id();\n$table->string('token');\n")
        git(self.root, "add", ".")
        self.assert_both_modes(0, "only migrations no release has shipped are changed")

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

    def test_a_clone_without_the_base_can_commit_anything_but_a_migration_change(self) -> None:
        (self.root / "notes.txt").write_text("notes\n")
        git(self.root, "add", ".")
        status, output = self.guard("--staged", "--base", "upstream-only/main")
        self.assertEqual(status, 0, output)
        self.unreleased.write_text("$table->id();\n$table->string('token');\n")
        git(self.root, "add", ".")
        status, output = self.guard("--staged", "--base", "upstream-only/main")
        self.assertEqual(status, 2, output)
        self.assertIn("base upstream-only/main not found", output)

    def test_a_merge_without_the_base_fails_closed(self) -> None:
        git(self.root, "checkout", "-q", "main")
        (self.root / "notes.txt").write_text("notes\n")
        git(self.root, "add", ".")
        git(self.root, "commit", "-q", "-m", "notes")
        git(self.root, "checkout", "-q", "feature")
        git(self.root, "merge", "-q", "--no-commit", "--no-ff", "main")
        status, output = self.guard("--staged", "--base", "upstream-only/main")
        self.assertEqual(status, 2, output)

    def snapshot(self) -> Path:
        """The pre-commit runner's snapshot: the staged index over the caller's objects, with HEAD but no refs."""
        snapshot = Path(self.directory.name) / "snapshot"
        git(snapshot.parent, "init", "-q", str(snapshot))
        (snapshot / ".git/objects/info/alternates").write_text(str(self.root / ".git/objects") + "\n")
        (snapshot / ".git/HEAD").write_text(subprocess.run(("git", "-C", str(self.root), "rev-parse", "HEAD"), capture_output=True, text=True, check=True).stdout)
        (snapshot / ".git/index").write_bytes((self.root / ".git/index").read_bytes())
        git(snapshot, "checkout-index", "--all", "--force")
        return snapshot

    def guard_in_snapshot(self, source: Path | None) -> tuple[int, str]:
        snapshot = self.snapshot()
        environment = {"CAPELL_PRE_COMMIT_SOURCE": str(source)} if source else {}
        output = io.StringIO()
        with mock.patch.dict("os.environ", environment), contextlib.redirect_stdout(output), contextlib.redirect_stderr(output):
            if not source:
                os.environ.pop("CAPELL_PRE_COMMIT_SOURCE", None)
            status = guard_module.main(["--base", "main", "--checkout", str(snapshot), "--staged"])
        return status, output.getvalue()

    def test_the_runner_snapshot_resolves_refs_in_the_callers_repository(self) -> None:
        self.shipped.write_text("$table->unique(['permission', 'guard_name'], 'renamed');\n")
        git(self.root, "add", ".")
        status, output = self.guard_in_snapshot(self.root)
        self.assertEqual(status, 1, output)
        self.assertIn("edited, but a release has already shipped it", output)

    def test_the_runner_snapshot_allows_an_unreleased_edit(self) -> None:
        self.unreleased.write_text("$table->id();\n$table->string('token');\n")
        git(self.root, "add", ".")
        status, output = self.guard_in_snapshot(self.root)
        self.assertEqual(status, 0, output)
        self.assertIn("only migrations no release has shipped are changed", output)

    def test_the_runner_snapshot_sees_the_callers_merge(self) -> None:
        git(self.root, "checkout", "-q", "main")
        self.shipped.write_text("$table->unique(['permission', 'guard_name'], 'main');\n")
        git(self.root, "commit", "-qam", "main edits the migration")
        git(self.root, "checkout", "-q", "feature")
        git(self.root, "merge", "-q", "--no-commit", "--no-ff", "main")
        status, output = self.guard_in_snapshot(self.root)
        self.assertEqual(status, 0, output)

    def test_a_snapshot_without_its_source_fails_closed(self) -> None:
        self.shipped.write_text("$table->unique(['permission', 'guard_name'], 'renamed');\n")
        git(self.root, "add", ".")
        status, output = self.guard_in_snapshot(None)
        self.assertEqual(status, 2, output)
        self.assertIn("base main not found", output)

    def test_a_source_whose_objects_the_snapshot_cannot_read_fails_closed(self) -> None:
        stranger = Path(self.directory.name) / "stranger"
        git(stranger.parent, "init", "-q", "-b", "main", str(stranger))
        git(stranger, "-c", "user.email=s@example.invalid", "-c", "user.name=S", "commit", "-q", "--allow-empty", "-m", "unrelated")
        git(stranger, "tag", "v9.9.9")
        self.shipped.write_text("$table->unique(['permission', 'guard_name'], 'renamed');\n")
        git(self.root, "add", ".")
        status, output = self.guard_in_snapshot(stranger)
        self.assertEqual(status, 2, output)
        self.assertIn("base main resolves in", output)


    def test_a_release_tag_the_snapshot_cannot_read_fails_closed(self) -> None:
        # The base resolves in both, but one release exists only in the source's own objects.
        source = Path(self.directory.name) / "clone"
        git(source.parent, "clone", "-q", "--shared", "--branch", "main", str(self.root), str(source))
        git(source, "checkout", "-q", "-b", "elsewhere")
        git(source, "-c", "user.email=s@example.invalid", "-c", "user.name=S", "commit", "-q", "--allow-empty", "-m", "elsewhere")
        git(source, "tag", "v9.9.9")
        git(source, "fetch", "-q", "--tags", str(self.root))
        self.unreleased.write_text("$table->id();\n$table->string('token');\n")
        git(self.root, "add", ".")
        status, output = self.guard_in_snapshot(source)
        self.assertEqual(status, 1, output)
        self.assertIn("release tags in", output)


if __name__ == "__main__":
    unittest.main()
