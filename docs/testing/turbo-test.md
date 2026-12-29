# Select tests for a small change

Run `scripts/turbo-test --dry-run` to inspect the tests and reasons selected from
`origin/main...HEAD`, staged and unstaged changes, and untracked files. Run
`scripts/turbo-test` to execute that selection. Paths replace diff discovery:

```sh
scripts/turbo-test --dry-run packages/core/src/Support/Media/YouTubeVideoUrl.php
scripts/turbo-test packages/core/src/Support/Media/YouTubeVideoUrl.php
```

Run from the checkout root, with PHP 8.4, Python 3 and Composer dependencies
installed. SQLite runs on the host, without Docker. PHP starts with the same
`memory_limit` as in the hosted database runs, because the installer hands that
limit to the commands it starts. Tests are matched by class
basename and fully qualified class references across root and package test trees.
Without a match, the corresponding `tests/Unit`, `tests/Feature` and other suite
folders are selected. Deleted classes are read from the base revision. The tool
fails when a PHP change has no eligible tests; supply the affected test path too.
Pest `--dirty` runs separately for edited root tests so it cannot filter out
mapped coverage. Package tests run by explicit path: Pest's default dirty filter
only recognises files under the root `tests` directory. This is a targeted check, not a replacement for release gates.

## Tests that need MySQL

Tag a test using Pest's group syntax:

```php
it('queries a native JSON column', function (): void {
    // Exercise the real database query and assert its result.
})->group('mysql');
```

PHPUnit `#[Group('mysql')]` and literal directory registrations such as
`pest()->group('mysql')->in('Feature/Database')` in `tests/Pest.php` are recognised.
A selected file containing a MySQL test uses MySQL for the entire invocation.
Changes to migration paths, JSON column/query calls or full-text search also
switch to MySQL. The tool checks `heavy status`, then runs through
`heavy run -w 1 turbo-test-mysql -- ...`. It starts this checkout's normal stack
with `./capell up -d app`, uses `./capell exec` as the normal application user,
creates a unique `testing_turbo_test_...` database and drops that database when
the test command finishes, including on failure. It leaves the stack available.
The stack credentials must permit creating and dropping `testing...` databases.
The stack's `mysql` service currently runs MariaDB, matching the normal harness.

## UI selection and safe changes

Filament and browser test files/groups are excluded for ordinary changes.
Changes under `app/Filament`, `src/Filament`, `resources/views`, or Livewire
components enable only tests matching the changed resource/component name.
Use descriptive resource test names, such as `PageResourceTest.php`. This PHP
selector does not execute JavaScript browser specs.

Markdown and translation-only changes, static HTML text node changes in Blade,
and config comment-only changes print `safe path: pint + render smoke only`.
Blade directives, expressions, attributes, PHP, script/style contents and config
values are treated conservatively as executable changes. The existing public
Blade render test supplies one smoke case; repositories with a named render
smoke test use that file instead. No smoke test is invented when none exists.

After tests, Pint runs on changed PHP files (or checks `--dirty --test` when
there are none, so an unrelated dirty PHP file cannot be rewritten).
PHPStan uses `phpstan/diff.neon` on changed PHP and direct class references.
Every failing command stops the run and returns a non-zero status. Dry runs do
not launch tests, formatters, analysis, Docker or heavy admission.

Run the hermetic regression with `bash tests/Shell/turbo-test.sh`.
