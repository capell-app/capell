<?php

declare(strict_types=1);

/**
 * Fails on a top-level `use Name;` import of a single-segment name in a PHP file with no
 * namespace. PHP warns "The use statement with non-compound name ... has no effect" when it
 * compiles such a file, and PHPUnit's failOnWarning then fails the whole run with every test passing.
 *
 * Usage: php scripts/check-non-compound-use-imports.php [path ...]   (default: every tracked PHP file)
 */

/**
 * @return list<int> line numbers of offending imports
 */
function nonCompoundUseImportLines(string $source): array
{
    $tokens = token_get_all($source);
    $lines = [];
    $depth = 0;
    $count = count($tokens);

    foreach ($tokens as $token) {
        if (is_array($token) && $token[0] === T_NAMESPACE) {
            return [];
        }
    }

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;

            continue;
        }

        if ($token === '}') {
            $depth--;

            continue;
        }

        if ($depth !== 0) {
            continue;
        }

        if (! is_array($token)) {
            continue;
        }

        if ($token[0] !== T_USE) {
            continue;
        }

        // Read the import list up to its `;`. Each comma-separated clause that is a single bare
        // name (no namespace separator and no alias) is a no-op import PHP warns about; this
        // covers `use function x;` and `use const X;` as well. Group uses (`use A\{B, C};`) are skipped.
        $clause = [];

        for ($j = $i + 1; $j < $count; $j++) {
            $next = $tokens[$j];

            if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            if ($next === '{' || $next === '(') {
                break;
            }

            if ($next === ',' || $next === ';') {
                if ($clause !== [] && is_array($clause[0]) && in_array($clause[0][0], [T_FUNCTION, T_CONST], true)) {
                    array_shift($clause);
                }

                if (count($clause) === 1 && is_array($clause[0]) && ($clause[0][0] === T_STRING
                    || ($clause[0][0] === T_NAME_FULLY_QUALIFIED && substr_count($clause[0][1], '\\') === 1))) {
                    $lines[] = $clause[0][2];
                }

                if ($next === ';') {
                    break;
                }

                $clause = [];

                continue;
            }

            $clause[] = $next;
        }
    }

    return $lines;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$root = dirname(__DIR__);
$paths = array_slice($argv, 1);

if ($paths === []) {
    exec('git -C ' . escapeshellarg($root) . ' ls-files -- "*.php"', $paths, $status);

    if ($status !== 0) {
        fwrite(STDERR, "check-non-compound-use-imports: git ls-files failed\n");
        exit(2);
    }
}

$offences = [];

foreach ($paths as $path) {
    $file = str_starts_with($path, '/') ? $path : $root . '/' . $path;

    if (! is_file($file)) {
        continue;
    }

    foreach (nonCompoundUseImportLines((string) file_get_contents($file)) as $line) {
        $offences[] = $path . ':' . $line;
    }
}

if ($offences !== []) {
    fwrite(STDERR, "A `use Name;` import of a single-segment name in a file with no namespace has no effect and makes PHP warn (PHPUnit failOnWarning then fails the run). Remove it; global names such as #[Override] resolve without an import:\n  " . implode("\n  ", $offences) . "\n");
    exit(1);
}

echo "check-non-compound-use-imports: passed\n";
