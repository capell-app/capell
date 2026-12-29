#!/usr/bin/env bash
# Real selector, isolated Git repository, command spies: no stack or database.
set -euo pipefail
export PATH="/opt/homebrew/opt/php@8.4/bin:$PATH"
TURBO_SCRIPT="$(cd "$(dirname "$0")/../.." && pwd)/scripts/turbo-test"
export TURBO_SCRIPT
python3 - <<'PY'
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import unittest


class TurboTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='turbo-test-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.git('init', '-q')
        self.git('config', 'user.email', 'fixture@example.test')
        self.git('config', 'user.name', 'Fixture')
        self.write('src/Actions/Widget.php', '<?php\nnamespace Example;\nfinal class Widget {}\n')
        self.write('tests/Unit/Actions/WidgetTest.php', "<?php\nit('works', fn () => true);\n")
        self.write('tests/Feature/ConsumerTest.php', '<?php\nuse Example\\Widget;\n')
        self.write('src/Consumer.php', '<?php\nuse Example\\Widget;\n')
        self.write('tests/Feature/WidgetPanelTest.php', "<?php\nuse Example\\Widget;\nit('panel', fn () => true)->group('filament');\n")
        self.write('tests/Browser/WidgetBrowserTest.php', '<?php\nuse Example\\Widget;\n')
        self.git('add', '.')
        self.git('commit', '-qm', 'baseline')
        self.git('update-ref', 'refs/remotes/origin/main', 'HEAD')

    def git(self, *args):
        return subprocess.check_output(['git', *args], cwd=self.root, text=True)

    def write(self, path, value):
        target = self.root / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(value)

    def select(self, *args, dry=True, expected=0, env=None):
        result = subprocess.run([os.environ['TURBO_SCRIPT'], *(['--dry-run'] if dry else []), *args],
                                cwd=self.root, text=True, capture_output=True, env=env)
        self.assertEqual(result.returncode, expected, result.stdout + result.stderr)
        return result.stdout

    def test_committed_staged_untracked_deleted_and_callers(self):
        self.write('src/Actions/Widget.php', '<?php\nnamespace Example;\nfinal class Widget { public const X = 1; }\n')
        self.git('add', 'src/Actions/Widget.php')
        self.git('commit', '-qm', 'change')
        output = self.select()
        self.assertIn('TEST: tests/Unit/Actions/WidgetTest.php -- filename starts with Widget', output)
        self.assertIn('TEST: tests/Feature/ConsumerTest.php -- references Example\\Widget', output)
        self.assertIn('ANALYSE: src/Consumer.php -- direct reference', output)
        self.assertNotIn('TEST: tests/Feature/WidgetPanelTest.php', output)
        self.assertNotIn('TEST: tests/Browser/', output)
        self.assertIn('sqlite :memory:', output)
        self.write('tests/Unit/Actions/WidgetTest.php', '<?php\n// changed test\n')
        self.git('add', 'tests/Unit/Actions/WidgetTest.php')
        self.write('tests/Unit/Actions/NewTest.php', '<?php\n')
        output = self.select()
        self.assertIn('PEST DIRTY: tests/Unit/Actions/NewTest.php tests/Unit/Actions/WidgetTest.php', output)
        (self.root / 'src/Actions/Widget.php').unlink()
        self.assertIn('references Example\\Widget', self.select())

    def test_mirror_fallback(self):
        self.write('src/Actions/Unknown.php', '<?php\nnamespace Example;\nclass Unknown {}\n')
        self.assertIn('mirrored directory for src/Actions/Unknown.php', self.select('src/Actions/Unknown.php'))

    def test_root_source_and_migration_directory_fallback(self):
        self.write('src/Unknown.php', '<?php\nnamespace Example;\nclass Unknown {}\n')
        self.assertIn('mirrored directory for src/Unknown.php', self.select('src/Unknown.php'))
        self.write('packages/demo/database/migrations/create_unknown.php', '<?php\n')
        self.write('packages/demo/tests/Feature/Database/Migrations/CreateRecordsTest.php', '<?php\n')
        self.assertIn('TEST: packages/demo/tests/Feature/Database/Migrations/CreateRecordsTest.php',
                      self.select('packages/demo/database/migrations/create_unknown.php'))

    def test_mysql_group_inherited_group_and_phpunit_attribute(self):
        self.write('tests/Unit/Actions/WidgetTest.php', "<?php\nit('mysql', fn () => true)->group('mysql');\n")
        self.assertIn('mysql group: tests/Unit/Actions/WidgetTest.php', self.select('src/Actions/Widget.php'))
        self.write('tests/Unit/Actions/WidgetTest.php', '<?php\n')
        self.write('tests/Pest.php', "<?php\npest()->group('mysql')->in('Unit/Actions');\n")
        self.assertIn('mysql group: tests/Unit/Actions/WidgetTest.php', self.select('src/Actions/Widget.php'))
        self.write('tests/Pest.php', "<?php\npest()->group('mysql')->in(__DIR__ . '/Unit/Actions');\n")
        self.assertIn('mysql group: tests/Unit/Actions/WidgetTest.php', self.select('src/Actions/Widget.php'))
        self.write('tests/Pest.php', '<?php\n')
        self.write('tests/Unit/Actions/WidgetTest.php', "<?php\n#[Group('mysql')]\nclass WidgetTest {}\n")
        self.assertIn('mysql group:', self.select('src/Actions/Widget.php'))

    def test_migration_json_and_fulltext_switch(self):
        for path, text in [('database/migrations/new.php', '<?php'),
                           ('src/Actions/Widget.php', "<?php\n$table->json('payload');"),
                           ('src/Actions/Widget.php', "<?php\n$query->whereFullText('body', 'term');"),
                           ('src/Actions/Widget.php', "<?php\n$query->orWhereJsonContains('meta', 'term');")]:
            with self.subTest(text=text):
                self.write(path, text)
                self.assertIn('DATABASE: mysql (normal stack, heavy weight 1)', self.select(path))

    def test_browser_test_change_does_not_enable_ui_groups(self):
        output = self.select('tests/Browser/WidgetBrowserTest.php')
        self.assertNotIn('TEST: tests/Browser/WidgetBrowserTest.php', output)
        self.assertIn('EXCLUDE: tests/Browser/WidgetBrowserTest.php', output)

    def test_only_matching_filament_resource(self):
        self.write('src/Filament/Resources/WidgetResource.php', '<?php\nnamespace Example;\nclass WidgetResource {}\n')
        self.write('tests/Feature/Filament/WidgetResourceTest.php', "<?php\nuse Example\\WidgetResource;\npest()->group('filament');\n")
        self.write('tests/Feature/Filament/OtherResourceTest.php', '<?php\nuse Example\\WidgetResource;\n')
        output = self.select('src/Filament/Resources/WidgetResource.php')
        self.assertIn('TEST: tests/Feature/Filament/WidgetResourceTest.php', output)
        self.assertNotIn('TEST: tests/Feature/Filament/OtherResourceTest.php', output)

    def test_safe_paths_and_executable_blade_or_config(self):
        self.write('README.md', 'Documentation')
        self.write('tests/Feature/RenderSmokeTest.php', '<?php\n')
        self.assertIn('safe path: pint + render smoke only', self.select('README.md'))
        self.assertIn('TEST: tests/Feature/RenderSmokeTest.php', self.select('README.md'))
        self.write('resources/views/greeting.blade.php', '<p>Hello</p>\n')
        self.write('config/demo.php', "<?php\nreturn ['x' => 1]; // first\n")
        self.git('add', '.')
        self.git('commit', '-qm', 'templates')
        self.git('update-ref', 'refs/remotes/origin/main', 'HEAD')
        self.write('resources/views/greeting.blade.php', '<p>Welcome</p>\n')
        self.assertIn('safe path:', self.select('resources/views/greeting.blade.php'))
        self.write('resources/views/greeting.blade.php', '<p>{{ dangerous() }}</p>\n')
        self.assertNotIn('safe path:', self.select('resources/views/greeting.blade.php'))
        self.write('config/demo.php', "<?php\nreturn ['x' => 1]; // revised\n")
        self.assertIn('safe path:', self.select('config/demo.php'))
        self.write('config/demo.php', "<?php\nreturn ['x' => 2]; // revised\n")
        self.assertNotIn('safe path:', self.select('config/demo.php'))

    def test_committed_config_and_blade_changes_are_not_safe(self):
        self.write('config/demo.php', "<?php\nreturn ['x' => 1];\n")
        self.write('resources/views/greeting.blade.php', '<p>Hello</p>\n')
        self.git('add', '.')
        self.git('commit', '-qm', 'baseline templates')
        self.git('update-ref', 'refs/remotes/origin/main', 'HEAD')
        self.write('config/demo.php', "<?php\nreturn ['x' => 2];\n")
        self.write('resources/views/greeting.blade.php', '<p>{{ execute() }}</p>\n')
        self.git('add', '.')
        self.git('commit', '-qm', 'executable change')
        for path in ('config/demo.php', 'resources/views/greeting.blade.php'):
            self.assertNotIn('safe path:', self.select(path))

    def test_migrations_deleted_files_and_same_namespace_callers(self):
        self.write('database/migrations/2026_01_01_create_widgets.php', '<?php\n')
        self.write('tests/Feature/WidgetsMigrationTest.php', "<?php\n$path = '2026_01_01_create_widgets';\n")
        self.assertIn('TEST: tests/Feature/WidgetsMigrationTest.php', self.select('database/migrations/2026_01_01_create_widgets.php'))
        self.write('src/Caller.php', '<?php\nnamespace Example;\nclass Caller { public function run() { return Widget::class; } }\n')
        self.assertIn('ANALYSE: src/Caller.php -- direct reference', self.select('src/Actions/Widget.php'))
        (self.root / 'src/Actions/Widget.php').unlink()
        (self.root / 'tests/Unit/Actions/WidgetTest.php').unlink()
        output = self.select()
        self.assertNotIn('ANALYSE: src/Actions/Widget.php', output)
        self.assertNotIn('TEST: tests/Unit/Actions/WidgetTest.php', output)

    def test_package_dirty_tests_and_generic_widget_folders(self):
        self.write('packages/demo/tests/Unit/WidgetTest.php', '<?php\n')
        output = self.select('packages/demo/tests/Unit/WidgetTest.php')
        self.assertIn('TEST: packages/demo/tests/Unit/WidgetTest.php', output)
        self.assertNotIn('PEST DIRTY:', output)
        self.write('src/Filament/Resources/Sites/Widgets/SiteAlertsWidget.php', '<?php\nnamespace Example;\nclass SiteAlertsWidget {}\n')
        self.write('tests/Feature/Filament/Resources/Sites/Widgets/SiteAlertsWidgetTest.php', '<?php\nuse Example\\SiteAlertsWidget;\n')
        self.write('tests/Feature/Filament/Resources/Pages/Widgets/PageWidgetTest.php', '<?php\nuse Example\\SiteAlertsWidget;\n')
        output = self.select('src/Filament/Resources/Sites/Widgets/SiteAlertsWidget.php')
        self.assertIn('TEST: tests/Feature/Filament/Resources/Sites/Widgets/SiteAlertsWidgetTest.php', output)
        self.assertNotIn('TEST: tests/Feature/Filament/Resources/Pages/Widgets/PageWidgetTest.php', output)

    def test_php_match_and_http_json_do_not_need_mysql(self):
        self.write('src/Actions/Widget.php', "<?php\nnamespace Example;\nclass Widget { function run() { return match ($this) { default => json_decode(json_encode($response->json('body'))) }; } }\n")
        self.assertIn('DATABASE: sqlite :memory:', self.select('src/Actions/Widget.php'))
        self.write('scripts/example.sh', "# fixture: $table->json('payload');\n")
        self.assertIn('DATABASE: sqlite :memory:', self.select('scripts/example.sh'))

    def spies(self, fail=''):
        # Observe the actual execution boundary and environment, rather than mirroring selection.
        for path in ('pest', 'pint', 'phpstan'):
            self.write('vendor/bin/' + path, '<?php file_put_contents(getenv("SPY_LOG"), implode(" ", $argv)." DB=".getenv("DB_CONNECTION").":".getenv("DB_DATABASE")." LIMIT=".get_cfg_var("memory_limit")."\\n", FILE_APPEND); if (getenv("SPY_FAIL") === basename($argv[0])) { throw new RuntimeException("Fixture failure"); }')
        return {**os.environ, 'SPY_LOG': str(self.root / 'calls'), 'SPY_FAIL': fail}

    def hosted_limit(self):
        # What a test sees of PHP's starting limit has to be the same here as in the hosted database runs.
        scripts = json.loads((Path(os.environ['TURBO_SCRIPT']).parents[1] / 'composer.json').read_text())['scripts']
        return re.search(r'php -d memory_limit=(\w+)', scripts['test:database:ci'])[1]

    def test_exec_sqlite_static_callers_and_failure_propagation(self):
        env = self.spies()
        self.select('src/Actions/Widget.php', dry=False, env=env)
        calls = (self.root / 'calls').read_text().splitlines()
        pest, pint, phpstan = (next((call for call in calls if tool in call), '') for tool in ('bin/pest', 'bin/pint', 'bin/phpstan'))
        self.assertIn('DB=sqlite::memory:', pest)
        self.assertIn('LIMIT=' + self.hosted_limit(), pest)
        self.assertIn('--exclude-group=filament,browser', pest)
        self.assertIn('src/Actions/Widget.php', pint)
        self.assertIn('src/Consumer.php', phpstan)
        (self.root / 'calls').unlink()
        self.select('src/Actions/Widget.php', dry=False, env=self.spies('pest'), expected=255)
        self.assertEqual(len((self.root / 'calls').read_text().splitlines()), 1)


    def test_named_filament_test_runs_without_group_exclusion(self):
        env = self.spies()
        output = self.select('tests/Feature/WidgetPanelTest.php')
        self.assertIn('TEST: tests/Feature/WidgetPanelTest.php -- changed test', output)
        self.assertNotIn('EXCLUDE: tests/Feature/WidgetPanelTest.php', output)
        self.select('tests/Feature/WidgetPanelTest.php', dry=False, env=env)
        pest = (self.root / 'calls').read_text().splitlines()[0]
        self.assertIn('tests/Feature/WidgetPanelTest.php', pest)
        self.assertIn('--exclude-group=browser', pest)
        self.assertNotIn('filament', pest.split('WidgetPanelTest.php', 1)[1])

    def test_mysql_dispatch_is_weight_one_and_drops_owned_database_after_failure(self):
        env = self.spies()
        self.write('tests/Unit/Actions/WidgetTest.php', "<?php\nit('mysql', fn () => true)->group('mysql');\n")
        self.write('bin/heavy', '#!/usr/bin/env python3\nimport os,sys\nwith open(os.environ["SPY_LOG"], "a") as f: f.write("HEAVY "+" ".join(sys.argv[1:])+"\\n")\nif "--" in sys.argv: os.execv(sys.argv[sys.argv.index("--")+1], sys.argv[sys.argv.index("--")+1:])\n')
        self.write('capell', '#!/usr/bin/env python3\nimport os,sys\nwith open(os.environ["SPY_LOG"], "a") as f: f.write("CAPELL "+" ".join(sys.argv[1:])+"\\n")\nraise SystemExit(17 if "vendor/bin/pest" in sys.argv else 0)\n')
        for name in ('bin/heavy', 'capell'):
            (self.root / name).chmod(0o755)
        env['PATH'] = str(self.root / 'bin') + ':' + os.environ['PATH']
        self.select('src/Actions/Widget.php', dry=False, expected=17, env=env)
        calls = (self.root / 'calls').read_text()
        self.assertIn('HEAVY run -w 1 turbo-test-mysql --', calls)
        self.assertIn('CAPELL up -d app', calls)
        self.assertIn('DB_CONNECTION=mysql DB_DATABASE=testing_turbo_test_', calls)
        self.assertIn('memory_limit=' + self.hosted_limit() + ' vendor/bin/pest', calls)
        self.assertRegex(calls, r'testing_turbo_test_[a-f0-9]{32} CREATE')
        self.assertRegex(calls, r'testing_turbo_test_[a-f0-9]{32} DROP')
        self.assertNotIn('vendor/bin/pint', calls)


unittest.main(verbosity=2)
PY
