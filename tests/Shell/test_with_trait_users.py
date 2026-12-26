#!/usr/bin/env python3
"""A changed trait must be analysed with every class that uses it: PHPStan reads a trait only inside such a class."""
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / 'scripts/guards/with-trait-users.py'
TRAIT = 'packages/core/src/Concerns/HasThing.php'
FILES = {
    TRAIT: 'namespace Demo\\Concerns;\ntrait HasThing\n{\n    public function thing(): string { return "{"; }\n}',
    'packages/core/src/Imported.php': 'namespace Demo;\nuse Demo\\Concerns\\HasThing;\nclass Imported\n{\n    use HasThing;\n}',
    'packages/core/src/Aliased.php': 'namespace Demo;\nuse Demo\\Concerns\\HasThing as Thing;\nclass Aliased { use Other, Thing { thing as other; } }',
    'packages/core/src/Grouped.php': 'namespace Demo;\nuse Demo\\Concerns\\{HasThing, Other};\nclass Grouped { use HasThing; }',
    'packages/core/src/Partly.php': 'namespace Demo;\nclass Partly { use Concerns\\HasThing; }',
    'packages/core/src/Concerns/Neighbour.php': "namespace Demo\\Concerns;\n// it's a comment {\nclass Neighbour { use HasThing; }",
    'tests/Full.php': '$user = new class { use \\Demo\\Concerns\\HasThing; };',
    'packages/core/src/Concerns/Wraps.php': 'namespace Demo\\Concerns;\ntrait Wraps { use HasThing; }',
    'packages/core/src/Wrapped.php': 'namespace Demo;\nuse Demo\\Concerns\\Wraps;\nclass Wrapped { use Wraps; }',
}
UNRELATED = {
    'packages/core/src/OnlyImports.php': 'namespace Demo;\nuse Demo\\Concerns\\HasThing;\nclass OnlyImports { public string $name = HasThing::class; }',
    'packages/core/src/SameName.php': 'namespace Demo;\nuse Elsewhere\\HasThing;\nclass SameName { use HasThing; }',
    'packages/core/src/InText.php': 'namespace Demo;\nclass InText { public string $code = "use \\\\Demo\\\\Concerns\\\\HasThing;"; }',
    'packages/core/src/Closure.php': 'namespace Demo\\Concerns;\nclass Closure { public function run($HasThing) { return function () use ($HasThing) {}; } }',
}


class WithTraitUsersTest(unittest.TestCase):
    def listed(self, *files):
        with tempfile.TemporaryDirectory() as directory:
            for path, code in {**FILES, **UNRELATED}.items():
                target = Path(directory, path)
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_text('<?php\n' + code + '\n')
            subprocess.run(['git', 'init', '-q'], cwd=directory, check=True)
            subprocess.run(['git', 'add', '.'], cwd=directory, check=True)
            return subprocess.run([str(SCRIPT), *files], cwd=directory, check=True, capture_output=True, text=True).stdout.splitlines()

    def test_a_changed_trait_brings_every_class_that_uses_it_also_through_another_trait(self):
        listed = self.listed(TRAIT)
        self.assertEqual(TRAIT, listed[0])
        self.assertEqual(sorted(FILES), sorted(listed))

    def test_other_files_stay_as_given(self):
        files = ['packages/core/src/Imported.php', 'packages/core/src/OnlyImports.php']
        self.assertEqual(files, self.listed(*files))

    def test_the_pull_request_check_and_the_push_hook_both_use_it(self):
        call = 'scripts/guards/with-trait-users.py "${files[@]}"'
        for path in ('.github/workflows/code-quality-and-styling.yml', 'scripts/guards/pre-push-analysis.sh'):
            text = (ROOT / path).read_text()
            self.assertIn(call, text, path)
            self.assertLess(text.index(call), text.index('composer analyze:diff -- "${files[@]}"'), path)


if __name__ == '__main__':
    unittest.main()
