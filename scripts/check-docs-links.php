<?php

declare(strict_types=1);

$repositoryRoot = getenv('CAPELL_DOCS_LINKS_ROOT') ?: dirname(__DIR__);

$markdownFiles = collectMarkdownFiles($repositoryRoot);
$brokenLinks = [];
$relativeLinkCount = 0;
$anchorsByMarkdownFile = [];

foreach ($markdownFiles as $markdownFile) {
    $contents = file_get_contents($markdownFile);

    if ($contents === false) {
        fwrite(STDERR, "Unable to read {$markdownFile}.\n");

        exit(1);
    }

    $sourceDirectory = dirname($markdownFile);
    $lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];

    foreach ($lines as $lineIndex => $line) {
        // A command, a bare address and a reference definition lead there too, so look at the whole line with its code.
        preg_match_all('#(?:https?://(?:www\.)?|git@)github\.com[/:]capell-app/capell-packages(?:\.git)?(?![\w-])[^\s)\]>"\'`]*#i', $line, $privateLinks);

        foreach ($privateLinks[0] as $privateLink) {
            $brokenLinks[] = sprintf(
                '%s:%d -> %s (readers cannot open that repository; link to https://github.com/capell-app/<package> or docs.capell.app)',
                relativeToRoot($markdownFile, $repositoryRoot),
                $lineIndex + 1,
                $privateLink,
            );
        }
    }

    foreach ($lines as $lineIndex => $line) {
        // Our own mark for something nobody has checked. A reader needs that said in words.
        if (preg_match('/\bbelieved:/i', $line) === 1) {
            $brokenLinks[] = sprintf('%s:%d -> believed: (say what was checked and what was not)', relativeToRoot($markdownFile, $repositoryRoot), $lineIndex + 1);
        }
    }

    foreach (linesWithoutCode($lines) as $lineIndex => $lineContents) {
        if (preg_match_all('/\]\(([^)]+)\)/', $lineContents, $matches) === false) {
            continue;
        }

        foreach ($matches[1] as $rawTarget) {
            $target = trim($rawTarget);

            if (! isRelativeLink($target)) {
                continue;
            }

            $relativeLinkCount++;
            $resolvableTarget = stripAnchor($target);
            $resolvedPath = $resolvableTarget === ''
                ? $markdownFile
                : $sourceDirectory . '/' . $resolvableTarget;

            if (! file_exists($resolvedPath)) {
                $relativeSource = relativeToRoot($markdownFile, $repositoryRoot);
                $lineNumber = $lineIndex + 1;
                $brokenLinks[] = sprintf('%s:%d -> %s', $relativeSource, $lineNumber, $target);

                continue;
            }

            $anchor = extractAnchor($target);
            if ($anchor === null) {
                continue;
            }

            if (anchorExists($resolvedPath, $anchorsByMarkdownFile, $anchor)) {
                continue;
            }

            $relativeSource = relativeToRoot($markdownFile, $repositoryRoot);
            $lineNumber = $lineIndex + 1;
            $brokenLinks[] = sprintf('%s:%d -> %s', $relativeSource, $lineNumber, $target);
        }
    }
}

// In-product help links live in PHP, Blade and config files, outside the markdown the loop above reads.
$sourceDocsLinkCount = 0;

foreach (collectSourceDocsLinks($repositoryRoot) as [$sourceFile, $lineNumber, $docsUrl]) {
    $sourceDocsLinkCount++;
    $problem = sourceDocsLinkProblem($repositoryRoot, $docsUrl, $anchorsByMarkdownFile);

    if ($problem !== null) {
        $brokenLinks[] = sprintf('%s:%d -> %s (%s)', relativeToRoot($sourceFile, $repositoryRoot), $lineNumber, $docsUrl, $problem);
    }
}

$fileCount = count($markdownFiles);
$brokenCount = count($brokenLinks);

printf(
    "%d files, %d relative links, %d in-product docs links, %d broken\n",
    $fileCount,
    $relativeLinkCount,
    $sourceDocsLinkCount,
    $brokenCount,
);

if ($brokenCount === 0) {
    fwrite(STDOUT, "All relative documentation links and in-product docs links resolve.\n");

    exit(0);
}

$displayLimit = 50;
$displayedLinks = array_slice($brokenLinks, 0, $displayLimit);

fwrite(STDERR, "Broken documentation links found:\n");

foreach ($displayedLinks as $brokenLink) {
    fwrite(STDERR, sprintf('- %s%s', $brokenLink, PHP_EOL));
}

$remaining = $brokenCount - count($displayedLinks);

if ($remaining > 0) {
    fwrite(STDERR, "...and {$remaining} more.\n");
}

exit(1);

/**
 * Collect every markdown file the checker should scan, relative to the repository root.
 *
 * @return list<string>
 */
function collectMarkdownFiles(string $repositoryRoot): array
{
    $markdownFiles = [];

    $rootReadme = $repositoryRoot . '/README.md';

    if (is_file($rootReadme)) {
        $markdownFiles[] = $rootReadme;
    }

    foreach (recursiveMarkdownFiles($repositoryRoot . '/docs') as $docsFile) {
        $markdownFiles[] = $docsFile;
    }

    $packageDirectories = glob($repositoryRoot . '/packages/*', GLOB_ONLYDIR) ?: [];

    foreach ($packageDirectories as $packageDirectory) {
        $packageReadme = $packageDirectory . '/README.md';

        if (is_file($packageReadme)) {
            $markdownFiles[] = $packageReadme;
        }

        foreach (recursiveMarkdownFiles($packageDirectory . '/docs') as $packageDocsFile) {
            $markdownFiles[] = $packageDocsFile;
        }
    }

    $markdownFiles = array_values(array_unique($markdownFiles));
    sort($markdownFiles);

    return $markdownFiles;
}

/**
 * Recursively collect every *.md file beneath the given directory.
 *
 * @return list<string>
 */
function recursiveMarkdownFiles(string $directory): array
{
    if (! is_dir($directory)) {
        return [];
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    );

    $markdownFiles = [];

    foreach ($iterator as $entry) {
        if (! $entry instanceof SplFileInfo) {
            continue;
        }

        if ($entry->isFile() && strtolower($entry->getExtension()) === 'md') {
            $markdownFiles[] = $entry->getPathname();
        }
    }

    return $markdownFiles;
}

/**
 * Every docs.capell.app link written into product source, with its file and line.
 *
 * @return list<array{0: string, 1: int, 2: string}>
 */
function collectSourceDocsLinks(string $repositoryRoot): array
{
    $links = [];

    foreach (glob($repositoryRoot . '/packages/*', GLOB_ONLYDIR) ?: [] as $packageDirectory) {
        foreach (['src', 'resources', 'config'] as $sourceDirectory) {
            $directory = $packageDirectory . '/' . $sourceDirectory;

            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $entry) {
                if (! $entry instanceof SplFileInfo) {
                    continue;
                }

                if (! $entry->isFile()) {
                    continue;
                }

                if (! in_array(strtolower($entry->getExtension()), ['php', 'js', 'ts', 'json'], true)) {
                    continue;
                }

                $lines = file($entry->getPathname(), FILE_IGNORE_NEW_LINES) ?: [];

                foreach ($lines as $lineIndex => $line) {
                    if (preg_match_all('#https://docs\.capell\.app/[A-Za-z0-9_./\#-]*#', $line, $matches) < 1) {
                        continue;
                    }

                    foreach ($matches[0] as $docsUrl) {
                        $links[] = [$entry->getPathname(), $lineIndex + 1, rtrim($docsUrl, '.')];
                    }
                }
            }
        }
    }

    return $links;
}

/**
 * Pages under /core/ are built from this repository's docs directory, so they can be checked here.
 * Links to other documentation sets cannot be resolved without building the site and are left alone.
 *
 * @param  array<string, array<string, true>>  $anchorsByMarkdownFile
 */
function sourceDocsLinkProblem(string $repositoryRoot, string $docsUrl, array &$anchorsByMarkdownFile): ?string
{
    $path = substr($docsUrl, strlen('https://docs.capell.app'));

    if (! str_starts_with($path, '/core/')) {
        return null;
    }

    $anchor = null;

    if (str_contains($path, '#')) {
        [$path, $anchor] = explode('#', $path, 2);
    }

    $relative = trim(substr($path, strlen('/core/')), '/');

    foreach ([$relative . '.md', $relative . '/index.md', $relative . '/README.md'] as $candidate) {
        $markdownFile = $repositoryRoot . '/docs/' . $candidate;

        if (! is_file($markdownFile)) {
            continue;
        }

        if ($anchor === null || $anchor === '' || anchorExists($markdownFile, $anchorsByMarkdownFile, $anchor)) {
            return null;
        }

        return 'the page has no such heading';
    }

    return 'no such page in docs/';
}

function isRelativeLink(string $target): bool
{
    if ($target === '') {
        return false;
    }

    return array_all(['http:', 'https:', 'mailto:'], fn (string $skippedPrefix): bool => ! str_starts_with($target, $skippedPrefix));
}

function stripAnchor(string $target): string
{
    $anchorPosition = strpos($target, '#');

    if ($anchorPosition === false) {
        return $target;
    }

    return substr($target, 0, $anchorPosition);
}

function extractAnchor(string $target): ?string
{
    $anchorPosition = strpos($target, '#');

    if ($anchorPosition === false) {
        return null;
    }

    return rawurldecode(substr($target, $anchorPosition + 1));
}

/**
 * @param  array<string, array<string, true>>  $anchorsByMarkdownFile
 */
function anchorExists(string $path, array &$anchorsByMarkdownFile, string $anchor): bool
{
    if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'md') {
        return false;
    }

    if (! array_key_exists($path, $anchorsByMarkdownFile)) {
        $anchorsByMarkdownFile[$path] = anchorsForMarkdownFile($path);
    }

    return array_key_exists($anchor, $anchorsByMarkdownFile[$path]);
}

/**
 * @return array<string, true>
 */
function anchorsForMarkdownFile(string $markdownFile): array
{
    $contents = file_get_contents($markdownFile);

    if ($contents === false) {
        return [];
    }

    $anchors = [];
    $headingOccurrences = [];
    $lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];
    $fenced = fencedLines($lines);

    foreach ($lines as $lineIndex => $line) {
        if ($fenced[$lineIndex]) {
            continue;
        }

        if (preg_match('/^ {0,3}#{1,6}\s+(.+?)\s*#*\s*$/u', $line, $headingMatches) === 1) {
            $slug = githubSlug($headingMatches[1]);

            if ($slug !== '') {
                $occurrence = $headingOccurrences[$slug] ?? 0;
                $headingOccurrences[$slug] = $occurrence + 1;
                $anchors[$occurrence === 0 ? $slug : sprintf('%s-%d', $slug, $occurrence)] = true;
            }
        }

        if (preg_match_all('/\bid\s*=\s*(["\'])([^"\']+)\1/i', $line, $idMatches) !== false) {
            foreach ($idMatches[2] as $id) {
                $anchors[$id] = true;
            }
        }
    }

    return $anchors;
}

/**
 * Which lines belong to a fenced code block, delimiters included. A fence opens with three or
 * more backticks (whose info string holds no backtick) or tildes, and closes only with a line
 * of the same character, at least as long, and nothing else; an unclosed fence runs to the end.
 *
 * @param  list<string>  $lines
 * @return list<bool>
 */
function fencedLines(array $lines): array
{
    $fenced = [];
    $fence = null;

    foreach ($lines as $line) {
        if ($fence !== null) {
            $fenced[] = true;

            if (preg_match('/^ {0,3}(`{3,}|~{3,})[ \t]*$/', $line, $closing) === 1
                && $closing[1][0] === $fence[0]
                && strlen($closing[1]) >= strlen($fence)) {
                $fence = null;
            }

            continue;
        }

        if (preg_match('/^ {0,3}(`{3,})[^`]*$/', $line, $opening) === 1
            || preg_match('/^ {0,3}(~{3,})/', $line, $opening) === 1) {
            $fence = $opening[1];
            $fenced[] = true;

            continue;
        }

        $fenced[] = false;
    }

    return $fenced;
}

/**
 * The lines with code removed, so an example such as `list['at'](-1)` is never read as a link.
 * Fenced lines are emptied. A code span opens with a run of backticks and closes with the next
 * run of the same length in the same block, so it can wrap onto the next line; its characters
 * become spaces and its newlines stay, so line numbers still match. A backslash-escaped
 * backtick opens nothing. Blocks end at a blank line, a fence, a heading, a table row or a
 * list item.
 *
 * @param  list<string>  $lines
 * @return list<string>
 */
function linesWithoutCode(array $lines): array
{
    $fenced = fencedLines($lines);
    $result = [];
    $block = [];

    foreach ($lines as $lineIndex => $line) {
        if ($fenced[$lineIndex] || trim($line) === '') {
            array_push($result, ...blockWithoutCodeSpans($block));
            $block = [];
            $result[] = '';

            continue;
        }

        $standsAlone = preg_match('/^ {0,3}(#{1,6}(\s|$)|\|)/', $line) === 1;

        if ($standsAlone || preg_match('/^\s*([-*+]|\d+[.)])\s/', $line) === 1) {
            array_push($result, ...blockWithoutCodeSpans($block));
            $block = [];
        }

        $block[] = $line;

        if ($standsAlone) {
            array_push($result, ...blockWithoutCodeSpans($block));
            $block = [];
        }
    }

    array_push($result, ...blockWithoutCodeSpans($block));

    return $result;
}

/**
 * @param  list<string>  $block
 * @return list<string>
 */
function blockWithoutCodeSpans(array $block): array
{
    if ($block === []) {
        return [];
    }

    $text = implode("\n", $block);
    $length = strlen($text);
    $index = 0;

    while ($index < $length) {
        if ($text[$index] === '\\') {
            $index += 2;

            continue;
        }

        if ($text[$index] !== '`') {
            $index++;

            continue;
        }

        $run = strspn($text, '`', $index);
        $search = $index + $run;
        $closing = null;

        while (($candidate = strpos($text, str_repeat('`', $run), $search)) !== false) {
            $candidateRun = strspn($text, '`', $candidate);

            if ($candidateRun === $run) {
                $closing = $candidate;

                break;
            }

            $search = $candidate + $candidateRun;
        }

        if ($closing === null) {
            $index += $run;

            continue;
        }

        for ($position = $index; $position < $closing + $run; $position++) {
            if ($text[$position] !== "\n") {
                $text[$position] = ' ';
            }
        }

        $index = $closing + $run;
    }

    return explode("\n", $text);
}

function githubSlug(string $heading): string
{
    $heading = strtolower($heading);
    $heading = str_replace(['`', '*', '_', '~', '[', ']', '(', ')', '!'], '', $heading);
    $heading = preg_replace('/[^\w\- ]/u', '', $heading) ?? '';

    return str_replace(' ', '-', $heading);
}

function relativeToRoot(string $path, string $repositoryRoot): string
{
    $prefix = $repositoryRoot . '/';

    if (str_starts_with($path, $prefix)) {
        return substr($path, strlen($prefix));
    }

    return $path;
}
