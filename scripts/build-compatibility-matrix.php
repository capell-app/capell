<?php

declare(strict_types=1);

/**
 * Build the compatibility matrix: which PHP, Laravel, Filament and database
 * versions each Capell Foundation line allows and which of them CI tests.
 *
 * Every fact comes from a file in this repository, so the result is the same
 * in a shallow CI checkout and in a full clone:
 *
 * - allowed versions: `require` in the aggregate composer.json;
 * - tested Laravel and Filament majors: composer.lock (pull request and merge-queue
 *   runs install it) and the Laravel legs. Only the major is recorded, so a routine
 *   lock update does not make the page stale;
 * - tested versions: the Test All matrix (scripts/test-all/TestAllMatrix.php) and
 *   every workflow in .github/workflows that runs Pest, itself or through a workflow it calls;
 * - lines and release dates: the `## vX.Y.0 - YYYY-MM-DD` headings in CHANGELOG.md;
 * - security dates: docs/operations/support-lines.json, when it exists.
 *
 * The current line is described from the working tree. Older lines keep the row
 * recorded in docs/operations/compatibility.json when they were current, so the
 * JSON is also the history of earlier lines.
 *
 * Usage:
 *   php scripts/build-compatibility-matrix.php          write the JSON and Markdown
 *   php scripts/build-compatibility-matrix.php --check  fail when either is stale
 */

/**
 * PHP minors to evaluate against the PHP constraint. Add a minor here when PHP
 * releases it, then regenerate; the page then says whether Capell allows it and
 * whether CI tests it.
 */
const COMPATIBILITY_KNOWN_PHP_MINORS = ['8.2', '8.3', '8.4', '8.5', '8.6'];

const COMPATIBILITY_JSON_PATH = 'docs/operations/compatibility.json';
const COMPATIBILITY_MARKDOWN_PATH = 'docs/operations/compatibility.md';

$repositoryRoot = rtrim(getenv('CAPELL_COMPATIBILITY_ROOT') ?: dirname(__DIR__), '/');
$check = in_array('--check', $argv, true);

try {
    $matrix = compatibilityBuildMatrix($repositoryRoot);
} catch (RuntimeException $runtimeException) {
    fwrite(STDERR, 'Unable to build the compatibility matrix: ' . $runtimeException->getMessage() . PHP_EOL);

    exit(1);
}

$outputs = [
    COMPATIBILITY_JSON_PATH => json_encode($matrix, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL,
    COMPATIBILITY_MARKDOWN_PATH => compatibilityRenderMarkdown($matrix),
];

if ($check) {
    $stale = [];

    foreach ($outputs as $path => $contents) {
        $current = is_file($repositoryRoot . '/' . $path) ? file_get_contents($repositoryRoot . '/' . $path) : null;

        if ($current !== $contents) {
            $stale[] = $path;
        }
    }

    if ($stale !== []) {
        fwrite(STDERR, "The compatibility matrix is stale.\n");

        foreach ($stale as $path) {
            fwrite(STDERR, sprintf('- %s does not match composer.json, composer.lock, the CI legs and CHANGELOG.md.%s', $path, PHP_EOL));
        }

        fwrite(STDERR, "Run `php scripts/build-compatibility-matrix.php` and commit the result.\n");

        exit(1);
    }

    fwrite(STDOUT, "The compatibility matrix is current.\n");

    exit(0);
}

foreach ($outputs as $path => $contents) {
    file_put_contents($repositoryRoot . '/' . $path, $contents);
}

fwrite(STDOUT, sprintf("Wrote %s and %s.\n", COMPATIBILITY_JSON_PATH, COMPATIBILITY_MARKDOWN_PATH));

/**
 * @return array{lines: list<array<string, mixed>>}
 */
function compatibilityBuildMatrix(string $root): array
{
    $composer = compatibilityReadJson($root . '/composer.json');
    $requires = is_array($composer['require'] ?? null) ? $composer['require'] : [];

    foreach (['php', 'laravel/framework', 'filament/filament'] as $package) {
        if (! is_string($requires[$package] ?? null)) {
            throw new RuntimeException(sprintf('composer.json does not require %s.', $package));
        }
    }

    $locked = compatibilityLockedVersions($root);
    $legs = compatibilityCiLegs($root);
    $releases = compatibilityMinorReleases($root);
    $supportLines = compatibilitySupportLines($root);

    if ($releases === []) {
        throw new RuntimeException('CHANGELOG.md has no `## vX.Y.0 - YYYY-MM-DD` heading.');
    }

    $currentLine = array_key_last($releases);
    $phpConstraint = $requires['php'];

    $current = [
        'line' => $currentLine,
        'status' => $supportLines[$currentLine]['status'] ?? 'current',
        'released' => $releases[$currentLine],
        'security_until' => $supportLines[$currentLine]['security_until'] ?? null,
        'php' => [
            'allowed' => $phpConstraint,
            'tested' => $legs['php'],
            'versions' => array_values(array_filter(array_map(
                static fn (string $minor): array => [
                    'version' => $minor,
                    'allowed' => compatibilityAllowsMinor($phpConstraint, $minor),
                    'tested' => in_array($minor, $legs['php'], true),
                ],
                compatibilityPhpMinors($legs['php']),
            ), static fn (array $version): bool => $version['allowed'] || $version['tested'])),
        ],
        'laravel' => [
            'allowed' => $requires['laravel/framework'],
            'tested' => compatibilityMajorLines([...$legs['laravel'], ...array_filter([$locked['laravel/framework'] ?? null])]),
        ],
        'filament' => [
            'allowed' => $requires['filament/filament'],
            'tested' => compatibilityMajorLines(array_filter([$locked['filament/filament'] ?? null])),
        ],
        'databases' => $legs['databases'],
    ];

    $lines = [];

    foreach (compatibilityPreviousLines($root) as $previous) {
        $line = $previous['line'] ?? null;
        if (! is_string($line)) {
            continue;
        }

        if ($line === $currentLine) {
            continue;
        }

        if (! array_key_exists($line, $releases)) {
            continue;
        }

        $previous['status'] = $supportLines[$line]['status'] ?? 'earlier line';
        $previous['security_until'] = $supportLines[$line]['security_until'] ?? ($previous['security_until'] ?? null);
        $lines[$line] = $previous;
    }

    $lines[$currentLine] = $current;
    uksort($lines, static fn (string $left, string $right): int => version_compare($right, $left));

    return ['lines' => array_values($lines)];
}

/**
 * @return array<string, mixed>
 */
function compatibilityReadJson(string $path): array
{
    if (! is_file($path)) {
        throw new RuntimeException(sprintf('%s is missing.', basename($path)));
    }

    $decoded = json_decode((string) file_get_contents($path), true);

    if (! is_array($decoded)) {
        throw new RuntimeException(sprintf('%s is not valid JSON.', basename($path)));
    }

    return $decoded;
}

/**
 * @return array<string, string>
 */
function compatibilityLockedVersions(string $root): array
{
    if (! is_file($root . '/composer.lock')) {
        return [];
    }

    $lock = compatibilityReadJson($root . '/composer.lock');
    $versions = [];

    foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
        if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
            $versions[$package['name']] = ltrim($package['version'], 'v');
        }
    }

    return $versions;
}

/**
 * @return array{php: list<string>, laravel: list<string>, databases: list<array{name: string, version: string}>}
 */
function compatibilityCiLegs(string $root): array
{
    $php = [];
    $laravel = [];
    $databases = [];

    $matrixPath = $root . '/scripts/test-all/TestAllMatrix.php';

    if (is_file($matrixPath)) {
        require_once $matrixPath;

        foreach (TestAllMatrix::all() as $cell) {
            $php[] = $cell['php'];
            $laravel[] = $cell['laravel'];

            if (($cell['database'] ?? null) === 'sqlite') {
                $databases[] = ['sqlite', ''];
            } elseif (isset($cell['database_version'])) {
                $databases[] = [$cell['database'], $cell['database_version']];
            }
        }
    }

    $workflows = glob($root . '/.github/workflows/*.yml') ?: [];
    sort($workflows);

    foreach ($workflows as $workflow) {
        $contents = (string) file_get_contents($workflow);

        // Only workflows that run the test suite count as tested legs; a lint or
        // release job that sets up PHP proves nothing about compatibility.
        if (! str_contains($contents, 'pest') && ! compatibilityCallsPest($root, $contents)) {
            continue;
        }

        foreach (compatibilityWorkflowValues($contents, ['php-version', 'php']) as $value) {
            $php[] = $value;
        }

        foreach (compatibilityWorkflowValues($contents, ['laravel']) as $value) {
            $laravel[] = $value;
        }

        if (preg_match_all('/^\s*image:\s*[\'"]?(mysql|mariadb|postgres):([0-9][0-9.]*)/m', $contents, $images, PREG_SET_ORDER) !== false) {
            foreach ($images as $image) {
                $databases[] = [$image[1] === 'postgres' ? 'postgresql' : $image[1], $image[2]];
            }
        }

        if (preg_match('/DB_CONNECTION[=:]\s*sqlite|^\s*db:\s*\[?\s*sqlite/m', $contents) === 1) {
            $databases[] = ['sqlite', ''];
        }
    }

    $php = array_values(array_unique(array_map(compatibilityPhpMinor(...), $php)));
    usort($php, version_compare(...));

    $laravel = array_values(array_unique($laravel));
    sort($laravel);

    $names = ['mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'postgresql' => 'PostgreSQL', 'sqlite' => 'SQLite'];
    $unique = [];

    foreach ($databases as [$family, $version]) {
        $unique[$family . ' ' . $version] = ['name' => $names[$family] ?? $family, 'version' => $version];
    }

    uasort($unique, static fn (array $left, array $right): int => [$left['name'], $left['version']] <=> [$right['name'], $right['version']]);

    return ['php' => $php, 'laravel' => $laravel, 'databases' => array_values($unique)];
}

/** Whether a workflow calls one of this repository's own workflows that runs the test suite. */
function compatibilityCallsPest(string $root, string $contents): bool
{
    preg_match_all('/^\s*uses:\s*\.\/(\.github\/workflows\/[\w.-]+)/m', $contents, $called);

    return array_any($called[1], static fn (string $path): bool => is_file($root . '/' . $path)
        && str_contains((string) file_get_contents($root . '/' . $path), 'pest'));
}

/**
 * Literal values of `key: value`, `key: [a, b]` and `- key: value` lines. Values
 * built from expressions (`${{ matrix.php }}`) are skipped: the matrix lines that
 * feed them are read instead.
 *
 * @param  list<string>  $keys
 * @return list<string>
 */
function compatibilityWorkflowValues(string $contents, array $keys): array
{
    $pattern = sprintf('/^\s*(?:-\s+)?(?:%s):\s*(.+?)\s*$/m', implode('|', array_map(static fn (string $key): string => preg_quote($key, '/'), $keys)));
    $values = [];

    if (preg_match_all($pattern, $contents, $matches) === false) {
        return [];
    }

    foreach ($matches[1] as $raw) {
        if (str_contains($raw, '${{')) {
            continue;
        }

        $raw = trim(preg_replace('/\s+#.*$/', '', $raw) ?? $raw);

        foreach (explode(',', trim($raw, '[]')) as $value) {
            $value = trim($value, " '\"");

            if (preg_match('/^\d+(\.(\d+|\*))*$/', $value) === 1) {
                $values[] = $value;
            }
        }
    }

    return $values;
}

/**
 * @param  list<string>  $versions
 * @return list<string>
 */
function compatibilityMajorLines(array $versions): array
{
    $majors = array_values(array_unique(array_map(
        static fn (string $version): string => explode('.', ltrim($version, 'v'))[0] . '.x',
        $versions,
    )));
    usort($majors, version_compare(...));

    return $majors;
}

function compatibilityPhpMinor(string $version): string
{
    $parts = explode('.', $version);

    return $parts[0] . '.' . ($parts[1] ?? '0');
}

/**
 * @param  list<string>  $tested
 * @return list<string>
 */
function compatibilityPhpMinors(array $tested): array
{
    $minors = array_values(array_unique([...COMPATIBILITY_KNOWN_PHP_MINORS, ...$tested]));
    usort($minors, version_compare(...));

    return $minors;
}

/**
 * @return array<string, string> minor line => release date, oldest first
 */
function compatibilityMinorReleases(string $root): array
{
    $changelog = is_file($root . '/CHANGELOG.md') ? (string) file_get_contents($root . '/CHANGELOG.md') : '';
    $releases = [];

    if (preg_match_all('/^## v?(\d+)\.(\d+)\.0 - (\d{4}-\d{2}-\d{2})\s*$/m', $changelog, $matches, PREG_SET_ORDER) !== false) {
        foreach ($matches as $match) {
            $releases[$match[1] . '.' . $match[2]] = $match[3];
        }
    }

    uksort($releases, version_compare(...));

    return $releases;
}

/**
 * @return array<string, array{status?: string, security_until?: string}>
 */
function compatibilitySupportLines(string $root): array
{
    $path = $root . '/docs/operations/support-lines.json';

    if (! is_file($path)) {
        return [];
    }

    $decoded = compatibilityReadJson($path);
    $entries = array_is_list($decoded) ? $decoded : ($decoded['lines'] ?? []);
    $lines = [];

    foreach (is_array($entries) ? $entries : [] as $entry) {
        if (! is_array($entry)) {
            continue;
        }

        if (! is_string($entry['line'] ?? null)) {
            continue;
        }

        $status = is_string($entry['status'] ?? null) ? $entry['status'] : null;

        if (($entry['lts'] ?? false) === true && $status !== null && ! str_contains(strtolower($status), 'lts')) {
            $status .= ' (LTS)';
        }

        $lines[$entry['line']] = array_filter([
            'status' => $status,
            'security_until' => is_string($entry['security_until'] ?? null) ? $entry['security_until'] : null,
        ], is_string(...));
    }

    return $lines;
}

/**
 * @return list<array<string, mixed>>
 */
function compatibilityPreviousLines(string $root): array
{
    $path = $root . '/' . COMPATIBILITY_JSON_PATH;

    if (! is_file($path)) {
        return [];
    }

    $decoded = json_decode((string) file_get_contents($path), true);
    $lines = is_array($decoded) ? ($decoded['lines'] ?? []) : [];

    return array_values(array_filter(is_array($lines) ? $lines : [], is_array(...)));
}

/**
 * Whether a Composer constraint admits any release of a PHP minor, judged by
 * its first and a late patch release. Supports the operators Capell uses
 * (`^`, `~`, comparisons, exact and wildcard versions, `||`); anything else
 * fails loudly instead of guessing.
 */
function compatibilityAllowsMinor(string $constraint, string $minor): bool
{
    return array_any([$minor . '.0', $minor . '.999'], fn (string $probe): bool => compatibilitySatisfies($constraint, $probe));
}

function compatibilitySatisfies(string $constraint, string $version): bool
{
    foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [] as $alternative) {
        $terms = preg_split('/\s*,\s*|\s+/', trim($alternative)) ?: [];
        $all = array_all($terms, fn (string $term): bool => $term === '' || compatibilitySatisfiesTerm($term, $version));

        if ($all) {
            return true;
        }
    }

    return false;
}

function compatibilitySatisfiesTerm(string $term, string $version): bool
{
    if ($term === '*') {
        return true;
    }

    if (preg_match('/^(\^|~|>=|<=|>|<|=|==)?v?(\d+(?:\.(?:\d+|\*))*)$/', $term, $match) !== 1) {
        throw new RuntimeException(sprintf('the constraint term "%s" is not supported by the matrix builder.', $term));
    }

    [$operator, $bound] = [$match[1], $match[2]];

    if (str_contains($bound, '*')) {
        $prefix = rtrim(str_replace('*', '', $bound), '.');

        return $prefix === '' || $version === $prefix || str_starts_with($version, $prefix . '.');
    }

    $parts = array_map(intval(...), explode('.', $bound));
    $normalised = implode('.', array_pad($parts, 3, 0));

    return match ($operator) {
        '^' => version_compare($version, $normalised, '>=') && version_compare($version, compatibilityCaretCeiling($parts), '<'),
        '~' => version_compare($version, $normalised, '>=') && version_compare($version, compatibilityTildeCeiling($parts), '<'),
        '>=' => version_compare($version, $normalised, '>='),
        '<=' => version_compare($version, $normalised, '<='),
        '>' => version_compare($version, $normalised, '>'),
        '<' => version_compare($version, $normalised, '<'),
        default => count($parts) === 3
            ? version_compare($version, $normalised, '==')
            : str_starts_with($version . '.', implode('.', $parts) . '.'),
    };
}

/**
 * @param  list<int>  $parts
 */
function compatibilityCaretCeiling(array $parts): string
{
    [$major, $minor, $patch] = array_pad($parts, 3, 0);

    if ($major > 0 || count($parts) === 1) {
        return ($major + 1) . '.0.0';
    }

    if ($minor > 0 || count($parts) === 2) {
        return '0.' . ($minor + 1) . '.0';
    }

    return '0.0.' . ($patch + 1);
}

/**
 * @param  list<int>  $parts
 */
function compatibilityTildeCeiling(array $parts): string
{
    if (count($parts) <= 2) {
        return ($parts[0] + 1) . '.0.0';
    }

    return $parts[0] . '.' . ($parts[1] + 1) . '.0';
}

/**
 * @param  array{lines: list<array<string, mixed>>}  $matrix
 */
function compatibilityRenderMarkdown(array $matrix): string
{
    $summary = [];
    $phpRows = [];

    foreach ($matrix['lines'] as $line) {
        $summary[] = [
            'Capell ' . $line['line'],
            (string) $line['status'],
            compatibilityFormatDate((string) $line['released']),
            compatibilityAllowedTested($line['php']['allowed'], implode(', ', $line['php']['tested'])),
            compatibilityAllowedTested($line['laravel']['allowed'], implode(', ', $line['laravel']['tested'])),
            compatibilityAllowedTested($line['filament']['allowed'], implode(', ', $line['filament']['tested'])),
            implode(', ', array_map(compatibilityDatabaseLabel(...), $line['databases'])),
            is_string($line['security_until'] ?? null) ? compatibilityFormatDate($line['security_until']) : 'See the [support policy](support-policy.md)',
        ];
    }

    $current = $matrix['lines'][0];

    foreach ($current['php']['versions'] as $version) {
        $phpRows[] = [
            'PHP ' . $version['version'],
            match (true) {
                $version['allowed'] && $version['tested'] => 'Supported and tested',
                $version['allowed'] => 'Allowed, not tested',
                default => 'Tested, not allowed by Composer',
            },
        ];
    }

    $markdown = <<<'MD'
        # Compatibility matrix

        Use this page to check what Capell runs on before you install, upgrade PHP, or upgrade Laravel or Filament.

        <!-- Generated by scripts/build-compatibility-matrix.php. Do not edit by hand: run `php scripts/build-compatibility-matrix.php` and commit the result. -->

        **Allowed** is what Composer lets you install: the constraint in Capell's aggregate `composer.json`. **Tested** is what Capell's continuous integration runs the test suite on. A version can be allowed but not tested; it may work, but no Capell test has proved it. A PHP version that is both is supported: a fault on it is a fault in Capell.

        ## Foundation lines

        MD;

    $markdown .= PHP_EOL . compatibilityTable(
        ['Line', 'Status', 'Line started', 'PHP allowed / tested', 'Laravel allowed / tested', 'Filament allowed / tested', 'Databases in CI', 'Security fixes until'],
        $summary,
    );

    $markdown .= PHP_EOL . sprintf("## PHP versions for Capell %s\n\n", $current['line']);
    $markdown .= compatibilityTable(['PHP', 'Capell ' . $current['line']], $phpRows);

    return $markdown . <<<'MD'

        ## Browsers, memory and Windows

        - **Browsers:** the admin supports the two newest versions of Chrome, Edge, Firefox and Safari.
        - **Memory:** Capell itself installs and runs with a PHP `memory_limit` of 128 MB. Extensions can need more; [PHP memory](marketplace-hosting.md#php-memory) has the limits that are enough with every extension installed.
        - **Windows:** Capell runs on Windows through the [Windows Subsystem for Linux](../getting-started/local-development.md#windows) (WSL 2). Running it on Windows itself is not tested.

        ## How to read this page

        - Pull requests and the merge queue install the versions in `composer.lock`, which tracks the newest Laravel and Filament releases in the tested major. The lowest version a constraint allows is not tested unless this page says so.
        - **Line started** is the date of the line's `## vX.Y.0` heading in `CHANGELOG.md`, not the date of the line's first tag.
        - **Databases in CI** are the engines continuous integration runs. MySQL and SQLite run the full test suite; PostgreSQL and MariaDB run narrower portability and MariaDB groups. Production needs one of them; SQLite uses the library bundled with PHP.
        - Capell's support dates do not follow PHP, Laravel or Filament end-of-life dates. The [support policy](support-policy.md) explains what each line receives.
        - The [installation requirements](../getting-started/install.md#requirements) list the PHP extensions and services an install needs.

        MD;
}

function compatibilityAllowedTested(string $allowed, string $tested): string
{
    return sprintf('`%s` / %s', $allowed, $tested === '' ? 'not tested' : $tested);
}

/**
 * @param  array{name: string, version: string}  $database
 */
function compatibilityDatabaseLabel(array $database): string
{
    return trim($database['name'] . ' ' . $database['version']);
}

function compatibilityFormatDate(string $date): string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    return $parsed === false ? $date : $parsed->format('j F Y');
}

/**
 * A Markdown table padded the way Prettier formats one, so the formatter leaves
 * the generated page unchanged.
 *
 * @param  list<string>  $headers
 * @param  list<list<string>>  $rows
 */
function compatibilityTable(array $headers, array $rows): string
{
    $widths = array_map(static fn (string $header): int => max(3, mb_strlen($header)), $headers);

    foreach ($rows as $row) {
        foreach ($row as $index => $cell) {
            $widths[$index] = max($widths[$index], mb_strlen($cell));
        }
    }

    $format = static fn (array $cells): string => '| ' . implode(' | ', array_map(
        static fn (string $cell, int $index): string => $cell . str_repeat(' ', $widths[$index] - mb_strlen($cell)),
        $cells,
        array_keys($cells),
    )) . ' |';

    $lines = [$format($headers), '| ' . implode(' | ', array_map(static fn (int $width): string => str_repeat('-', $width), $widths)) . ' |'];

    foreach ($rows as $row) {
        $lines[] = $format($row);
    }

    return implode(PHP_EOL, $lines) . PHP_EOL;
}
