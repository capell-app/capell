#!/usr/bin/env python3
"""Conservative, dependency-free test selection for a small PHP diff."""
import argparse
import os
from pathlib import Path
import re
import shlex
import subprocess
import sys
import time
import uuid

# PHP starts with the limit of the hosted database runs (composer.json, test:database:ci). phpunit.xml sets the
# limit in force; the installer reads the one PHP started with and hands it to the commands it runs.
PEST = ['php', '-d', 'memory_limit=2G', 'vendor/bin/pest']


def capture(*args):
    return subprocess.check_output(args, text=True).strip()


def git_paths(*args):
    return set(subprocess.check_output(['git', *args, '-z']).decode().split('\0')) - {''}


def content(path):
    return Path(path).read_text(errors='replace') if Path(path).is_file() else ''


def old_content(path, base):
    result = subprocess.run(['git', 'show', f'{base}:{path}'], capture_output=True, text=True)
    return result.stdout if result.returncode == 0 else ''


def classes(source):
    namespace = re.search(r'\bnamespace\s+([\w\\]+)\s*[;{]', source)
    return [(namespace[1] + '\\' if namespace else '') + name for name in
            re.findall(r'^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)', source, re.M)]


def references(source, name):
    if name in source or name.replace('\\', '\\\\') in source:
        return True
    namespace, _, basename = name.rpartition('\\')
    own_namespace = re.search(r'\bnamespace\s+([\w\\]+)\s*[;{]', source)
    if own_namespace and own_namespace[1] == namespace and re.search(r'\b' + re.escape(basename) + r'\b', source):
        return True
    for prefix, imports in re.findall(r'\buse\s+([\w\\]+)\{([^}]+)\}', source):
        if any(prefix + item.strip().split(' as ')[0] == name for item in imports.split(',')):
            return True
    return False


def groups(source):
    calls = re.findall(r'(?:->group|#\[\s*(?:[\w\\]+\\)?Group)\s*\(([^)]*)\)', source, re.S)
    return {name.lower() for call in calls for name in re.findall(r'[\'"]([\w-]+)[\'"]', call)}


def test_groups(path):
    result = groups(content(path))
    # Pest directory/file registrations, including root tests/Pest.php's ../packages paths.
    ancestors = [Path('tests/Pest.php'), *[p / 'Pest.php' for p in Path(path).parents]]
    for config in set(ancestors):
        for statement in content(config).split(';'):
            if '->in(' not in statement:
                if '->group(' in statement:
                    result |= groups(statement)
                continue
            targets = re.findall(r'->in\s*\((.*?)\)', statement, re.S)
            for block in targets:
                for expression in block.split(','):
                    expression = expression.strip().replace('__DIR__', repr(str(config.parent.resolve())))
                    if not re.fullmatch(r"['\"][^'\"]*['\"](?:\s*\.\s*['\"][^'\"]*['\"])*", expression):
                        continue
                    target = ''.join(re.findall(r"['\"]([^'\"]*)['\"]", expression))
                    directory = (config.parent / target).resolve()
                    if Path(path).resolve().is_relative_to(directory):
                        result |= groups(statement)
    return result


def is_ui(path):
    return bool(re.search(r'(?:^|/)(?:Filament|Livewire|Browser)(?:/|\.)|(?:^|/)resources/views/', path, re.I))


def resource_keys(path):
    # Match PageResource, PageResource/Pages/EditPage, and page-resource Blade paths.
    parts = path.removesuffix('.php').removesuffix('.blade').split('/')
    start = next((i + 1 for i, part in enumerate(parts) if part.lower() in
                  {'filament', 'livewire', 'views'}), len(parts) - 1)
    keys = set()
    for part in parts[start:]:
        key = re.sub(r'[-_.]', '', part).lower().removesuffix('test').removesuffix('resource')
        if key and key not in {'resources', 'resource', 'pages', 'tests', 'feature', 'unit', 'browser',
                              'widgets', 'components', 'tables', 'schemas', 'forms', 'actions', 'concerns', 'tabs'}:
            keys.add(key)
    return keys


def safe_change(path, before, after):
    if path.endswith('.md') or re.search(r'(?:^|/)lang/', path):
        return True
    if path.endswith('.blade.php'):
        if before == after:
            return False
        # Only static HTML text nodes. Directives, PHP, interpolations and attributes stay exact.
        if not before or any(re.search(r'<script|<style|<\?', text, re.I) for text in (before, after)):
            return False
        skeleton = lambda text: re.sub(r'(?<=>)[^<>]*(?=<)', lambda m: m[0] if re.search(r'@|\{|\}|\$', m[0]) else '', text)
        return skeleton(before) == skeleton(after)
    if re.search(r'(?:^|/)config/.*\.php$', path) and before and after and before != after:
        tokenize = '''$s=stream_get_contents(STDIN); foreach(token_get_all($s) as $t) {
if(is_array($t)) {if(!in_array($t[0],[T_COMMENT,T_DOC_COMMENT,T_WHITESPACE])) echo $t[0].":".$t[1]."\\n";}
else echo $t."\\n";}'''
        def tokens(text):
            return subprocess.check_output(['php', '-r', tokenize], input=text, text=True)
        return tokens(before) == tokens(after)
    return False


def run(command, environment=None):
    print('RUN: ' + shlex.join(command), flush=True)
    subprocess.run(command, env=environment, check=True)


def mysql_worker(arguments):
    # Use the checkout's Compose wrapper and an exclusively owned disposable test database.
    database = 'testing_turbo_test_' + uuid.uuid4().hex
    ddl = '''$n=$argv[1]; if(!preg_match('/^testing_turbo_test_[a-f0-9]{32}$/D',$n)) throw new RuntimeException('Unsafe test database name');
$p=new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT'),getenv('DB_USERNAME'),getenv('DB_PASSWORD'));
$p->exec($argv[2].' DATABASE `'.$n.'`');'''
    run(['./capell', 'up', '-d', 'app'])
    ddl_command = ['./capell', 'exec', 'php', '-r', ddl, database]
    run([*ddl_command, 'CREATE'])
    try:
        run(['./capell', 'exec', 'env', 'APP_ENV=testing', 'DB_CONNECTION=mysql',
             'DB_DATABASE=' + database, 'DB_URL=', *PEST, *arguments])
    finally:
        run([*ddl_command, 'DROP'])


def main():
    if len(sys.argv) > 1 and sys.argv[1] == '--mysql-worker':
        mysql_worker(sys.argv[2:])
        return
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--dry-run', action='store_true')
    parser.add_argument('paths', nargs='*', help='Repository-relative changed files or directories')
    args = parser.parse_args()
    os.chdir(capture('git', 'rev-parse', '--show-toplevel'))
    tracked = git_paths('ls-files', '--cached', '--others', '--exclude-standard')
    dirty = git_paths('diff', '--name-only', 'HEAD') | git_paths('ls-files', '--others', '--exclude-standard')
    base = capture('git', 'merge-base', 'origin/main', 'HEAD')
    # Test files named on the command line always run, whatever their group.
    explicit = set()
    if args.paths:
        changed = set()
        for raw in args.paths:
            path = Path(raw).resolve()
            if not path.is_relative_to(Path.cwd()):
                parser.error('Paths must be inside this checkout: ' + raw)
            relative = path.relative_to(Path.cwd()).as_posix()
            matches = {p for p in tracked if p == relative or p.startswith(relative.rstrip('/') + '/')}
            if not matches:
                parser.error('No tracked or untracked files match: ' + raw)
            changed |= matches
            if relative in tracked:
                explicit.add(relative)
    else:
        changed = git_paths('diff', '--name-only', 'origin/main...HEAD') | dirty
    if not changed:
        print('No changed files.')
        return
    sources = {p: content(p) for p in tracked if p.endswith('.php') and not p.endswith('.blade.php') and Path(p).is_file()}
    tests = {p for p in sources if re.search(r'(?:^|/)tests/', p) and p.endswith('Test.php')}
    selected = {}
    def pick(path, reason):
        selected.setdefault(path, set()).add(reason)
    before = {p: old_content(p, base) for p in changed}
    safe = all(safe_change(p, before[p], content(p)) for p in changed)
    changed_classes = {p: classes(sources.get(p, '')) + classes(before[p]) for p in changed if p.endswith('.php')}
    for path, names in changed_classes.items():
        if path in tests:
            pick(path, 'changed test')
            continue
        matches = set()
        for name in set(names):
            basename = name.split('\\')[-1]
            for test in sorted(tests):
                if Path(test).name.startswith(basename):
                    pick(test, f'filename starts with {basename}')
                    matches.add(test)
                if references(sources[test], name):
                    pick(test, f'references {name}')
                    matches.add(test)
        if re.search(r'(?:^|/)database/migrations/', path):
            for test in tests:
                if Path(path).stem in sources[test]:
                    pick(test, 'references migration ' + Path(path).name)
                    matches.add(test)
        if not matches:
            # packages/foo/src/Actions -> packages/foo/tests/{Unit,Feature,...}/Actions
            match = re.fullmatch(r'(?:(packages/[^/]+)/)?(src|app|database)(?:/(.*))?', str(Path(path).parent))
            if match:
                root = (match[1] + '/' if match[1] else '') + 'tests/'
                suffix = (match[3] or '').strip('/').lower()
                suffixes = [suffix] if match[2] != 'database' else [suffix, 'database/' + suffix]
                for test in tests:
                    remainder = test.removeprefix(root).lower()
                    if test.startswith(root) and any(not suffix or remainder.startswith(suffix + '/') or
                                                    remainder.partition('/')[2].startswith(suffix + '/')
                                                    for suffix in suffixes):
                        pick(test, 'mirrored directory for ' + path)
    ui_changes = [p for p in changed if not re.search(r'(?:^|/)tests/', p) and
                  re.search(r'(?:^|/)(?:app|src)/Filament/|(?:^|/)resources/views/|(?:^|/)Livewire/', p, re.I)]
    ui_keys = set().union(*(resource_keys(p) for p in ui_changes)) if ui_changes else set()
    for path in ui_changes:
        for test in tests:
            if ui_keys & resource_keys(test):
                pick(test, 'matching UI resource for ' + path)
    group_map = {p: test_groups(p) for p in selected}
    excluded = set()
    for test in list(selected):
        # A named Filament test runs on SQLite; a browser test still needs a real browser, so it stays excluded.
        browser = bool(re.search(r'(?:^|/)Browser/', test)) or 'browser' in group_map[test]
        if (is_ui(test) or group_map[test] & {'filament', 'browser'}) and (test not in explicit or browser):
            if not ui_changes or not (ui_keys & resource_keys(test)):
                excluded.add(test)
                del selected[test]
    smoke = None
    if safe:
        selected.clear()
        print('safe path: pint + render smoke only')
        smoke_candidates = sorted(t for t in tests if re.search(r'Render.*Smoke|Smoke.*Render', t))
        if smoke_candidates:
            smoke = smoke_candidates[0]
        elif 'packages/frontend/tests/Feature/StaticBladeRenderingTest.php' in tests:
            smoke = 'packages/frontend/tests/Feature/StaticBladeRenderingTest.php'
        if smoke:
            pick(smoke, 'render smoke' if smoke_candidates else 'render smoke: blade-only public page')
    mysql_reasons = []
    if not safe:
        for path in changed:
            if not path.endswith('.php'):
                continue
            if re.search(r'(?:^|/)database/migrations/', path):
                mysql_reasons.append('migration: ' + path)
            diff = subprocess.check_output(['git', 'diff', '--no-ext-diff', '--unified=0', base, '--', path], text=True)
            if path not in before or not before[path]:
                diff += content(path)
            changed_lines = '\n'.join(line[1:] for line in diff.splitlines()
                                      if line.startswith(('+', '-')) and not line.startswith(('+++', '---')))
            if not before[path]:
                changed_lines += content(path)
            blueprint_variables = {'table', 'blueprint'} | set(re.findall(r'Blueprint\s+\$(\w+)', content(path) + before[path]))
            json_column = any(re.search(r'\$' + re.escape(variable) + r'\s*->\s*jsonb?\s*\(', changed_lines)
                              for variable in blueprint_variables)
            if json_column or re.search(r'\b(?:(?:or)?whereJson\w*|(?:or)?whereFullText|fullText|JSON_(?:EXTRACT|CONTAINS(?:_PATH)?|SEARCH|VALUE|QUERY|SET|REMOVE|UNQUOTE|ARRAY(?:AGG)?|OBJECT(?:AGG)?|OVERLAPS|LENGTH|TYPE|VALID|TABLE|MERGE\w*|REPLACE|INSERT|KEYS|PRETTY|DEPTH))\s*\(|\bMATCH\s*\([^;]+?\)\s*AGAINST\s*\(', changed_lines, re.I):
                mysql_reasons.append('JSON column/query or full-text search: ' + path)
        for test in selected:
            if 'mysql' in test_groups(test):
                mysql_reasons.append('mysql group: ' + test)
    mysql = bool(mysql_reasons)
    print('DATABASE: ' + ('mysql (normal stack, heavy weight 1)' if mysql else 'sqlite :memory: (host, no stack)'))
    for reason in mysql_reasons:
        print('  reason: ' + reason)
    for test, reasons in sorted(selected.items()):
        print('TEST: ' + test + ' -- ' + '; '.join(sorted(reasons)))
    for test in sorted(excluded):
        print('EXCLUDE: ' + test + ' -- filament/browser outside the changed resource')
    php_paths = sorted(p for p in changed if p in sources)
    names = {name for values in changed_classes.values() for name in values}
    analysis = sorted(set(php_paths) | {p for p, text in sources.items() if any(references(text, name) for name in names)})
    if safe:
        analysis = []
    for path in analysis:
        print('ANALYSE: ' + path + (' -- changed PHP' if path in php_paths else ' -- direct reference'))
    print('PINT: ' + (' '.join(php_paths) if php_paths else '--dirty --test'))
    # --dirty intersects Pest's path list. Keep mapped tests in their own invocation.
    named_tests = sorted(set(selected) & explicit) if not safe else []
    dirty_tests = sorted(p for p in set(selected) & dirty if p.startswith('tests/') and p not in named_tests) if not safe else []
    if dirty_tests:
        print('PEST DIRTY: ' + ' '.join(dirty_tests))
    if args.dry_run:
        return
    if not selected and any(p.endswith('.php') for p in changed) and not safe:
        raise RuntimeError('No eligible tests found; pass the affected test path explicitly.')
    environment = {**os.environ, 'DB_CONNECTION': 'sqlite', 'DB_DATABASE': ':memory:', 'DB_URL': ''}
    options = ['--configuration=phpunit.xml', '--compact', '--exclude-group=filament,browser'] if not ui_changes else ['--configuration=phpunit.xml', '--compact']
    if safe and smoke and not smoke_candidates:
        options += ['--filter=renders blade-only public pages']
    if mysql and selected:
        run(['heavy', 'status'])
    # A named test runs its filament cases too: they are what was asked for.
    named_options = [o for o in options if not o.startswith('--exclude-group=')] + ['--exclude-group=browser']
    batches = [(sorted(set(selected) - set(dirty_tests) - set(named_tests)), options),
               (dirty_tests, [*options, '--dirty']), (named_tests, named_options)]
    for paths, batch_options in batches:
        if not paths:
            continue
        pest_args = [*paths, *batch_options]
        if mysql:
            run(['heavy', 'run', '-w', '1', 'turbo-test-mysql', '--', sys.executable,
                 str(Path(__file__).resolve()), '--mysql-worker', *pest_args])
        else:
            run([*PEST, *pest_args], environment)
    run(['php', 'vendor/bin/pint', *(php_paths or ['--dirty', '--test'])])
    if analysis:
        run(['php', 'vendor/bin/phpstan', 'analyse', '-c', 'phpstan/diff.neon', '--memory-limit=2G', *analysis])


if __name__ == '__main__':
    started = time.monotonic()
    try:
        main()
    except subprocess.CalledProcessError as error:
        raise SystemExit(error.returncode or 1)
    except (OSError, RuntimeError) as error:
        print('turbo-test: ' + str(error), file=sys.stderr)
        raise SystemExit(1)
    finally:
        print(f'Elapsed: {time.monotonic() - started:.2f}s', flush=True)
