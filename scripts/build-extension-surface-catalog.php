#!/usr/bin/env php
<?php

declare(strict_types=1);

use Capell\Core\Actions\Extensions\BuildExtensionSurfaceCatalogAction;
use Capell\Core\Data\Extensions\ExtensionSurfaceCatalogEntryData;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$entries = (new BuildExtensionSurfaceCatalogAction)->handle();
$jsonPath = $root . '/docs/packages/extension-surface-catalog.json';
$markdownPath = $root . '/docs/packages/extension-surface-catalog.md';
$stabilityPath = $root . '/docs/packages/stability.md';
$json = json_encode([
    'schemaVersion' => 1,
    'generatedFrom' => BuildExtensionSurfaceCatalogAction::class,
    'surfaces' => array_map(static fn (ExtensionSurfaceCatalogEntryData $entry): array => [
        'id' => $entry->id,
        'kind' => $entry->kind,
        'identifier' => $entry->identifier,
        'ownerPackage' => $entry->ownerPackage,
        'stability' => $entry->stability->value,
        'introducedVersion' => $entry->introducedVersion,
        'summary' => $entry->summary,
        ...($entry->contractTestReferences === [] ? [] : [
            'contractTestReferences' => $entry->contractTestReferences,
        ]),
        'contractTestId' => $entry->contractTestId,
    ], $entries),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;

$table = [['Stable ID', 'Kind', 'Identifier', 'Owner', 'Stability', 'Summary']];

foreach ($entries as $entry) {
    $table[] = [
        sprintf('`%s`', $entry->id),
        $entry->kind,
        '`' . str_replace('|', '\\|', $entry->identifier) . '`',
        sprintf('`%s`', $entry->ownerPackage),
        $entry->stability->value,
        $entry->summary,
    ];
}

$widths = [];

foreach ($table as $row) {
    foreach ($row as $column => $value) {
        $widths[$column] = max($widths[$column] ?? 3, mb_strwidth($value));
    }
}

$formatRow = static function (array $row) use ($widths): string {
    $cells = [];

    foreach ($row as $column => $value) {
        $cells[] = $value . str_repeat(' ', $widths[$column] - mb_strwidth((string) $value));
    }

    return '| ' . implode(' | ', $cells) . ' |';
};
$rows = array_map($formatRow, $table);
array_splice($rows, 1, 0, [$formatRow(array_map(static fn (int $width): string => str_repeat('-', $width), $widths))]);
$contractTestReferenceRows = [];

foreach ($entries as $entry) {
    if ($entry->contractTestReferences === []) {
        continue;
    }

    $references = array_map(
        static fn (string $reference): string => sprintf('[%s](%s)', basename((string) parse_url($reference, PHP_URL_PATH)), $reference),
        $entry->contractTestReferences,
    );
    $contractTestReferenceRows[] = sprintf('- `%s`: %s', $entry->id, implode(', ', $references));
}

$markdown = implode(PHP_EOL, [
    '# Extension surface catalogue',
    '',
    'Generated from executable metadata by `scripts/build-extension-surface-catalog.php`. JSON is the machine-readable source; this page is the human index.',
    '',
    ...$rows,
    '',
    '## Contract test references',
    '',
    ...$contractTestReferenceRows,
    '',
    'Stable entries have a direct contract test ID in the JSON catalogue. Experimental entries may change before the first public release. Internal entries are not extension APIs.',
    '',
    'Compatibility enforcement is active in `stable-extension-api-baseline.json`; drift requires an explicit compatibility decision and is never silently reformatted away.',
    '',
]);

// The short answer for an evaluator: which surfaces carry the 1.x promise, grouped by what an author is doing, and
// which registries and contracts may still change. The first matching rule names a stable surface's job.
$jobRules = [
    'Project builds' => ['ProjectBuild', 'project-build'],
    'Cache invalidation' => ['Cache'],
    'Render hooks' => ['RenderHook'],
    'Settings' => ['Setting'],
    'Content widgets' => ['ContentWidget'],
    'Site specs' => ['SiteSpec', 'site-spec'],
    'Admin screens' => ['Capell\\Admin\\'],
    'Events' => ['Events\\'],
    'Reporting' => ['Reporting\\'],
];
$fallbackJob = 'Package setup and testing';
// Registries and contracts planned for promotion to stable (no date); every other experimental surface has no plan yet.
$plannedForStable = [
    'HealthCheckRegistry', 'CacheDependencyRegistry', 'ScheduledPublicationRegistry', 'PublicRenderDataContributorRegistry', 'capell.health-checks',
];
$jobOf = static function (ExtensionSurfaceCatalogEntryData $entry) use ($jobRules, $fallbackJob): string {
    foreach ($jobRules as $job => $needles) {
        foreach ($needles as $needle) {
            if (str_contains($entry->identifier, $needle)) {
                return $job;
            }
        }
    }

    return $fallbackJob;
};
$markdownTable = static function (array $table): array {
    $widths = [];

    foreach ($table as $row) {
        foreach ($row as $column => $value) {
            $widths[$column] = max($widths[$column] ?? 3, mb_strwidth((string) $value));
        }
    }

    $format = static fn (array $row): string => '| ' . implode(' | ', array_map(
        static fn (string $value, int $column): string => $value . str_repeat(' ', $widths[$column] - mb_strwidth($value)),
        $row,
        array_keys($row),
    )) . ' |';
    $lines = array_map($format, $table);
    array_splice($lines, 1, 0, [$format(array_map(static fn (int $width): string => str_repeat('-', $width), $widths))]);

    return $lines;
};
$shortName = static fn (string $identifier): string => str_contains($identifier, '\\') ? substr($identifier, (int) strrpos($identifier, '\\') + 1) : $identifier;
$counts = ['stable' => 0, 'experimental' => 0, 'internal' => 0];

foreach ($entries as $entry) {
    $counts[$entry->stability->value]++;
}

$listedExperimentalKinds = ['registry', 'contract', 'tagged-service', 'render-hook', 'facade'];
$stableByJob = [];
$experimental = [];

foreach ($entries as $entry) {
    if ($entry->stability->value === 'stable') {
        $stableByJob[$jobOf($entry)][] = $entry;
    } elseif ($entry->stability->value === 'experimental' && in_array($entry->kind, $listedExperimentalKinds, true)) {
        $experimental[] = $entry;
    }
}

$otherKinds = [];

foreach ($entries as $entry) {
    if ($entry->stability->value === 'experimental' && ! in_array($entry->kind, $listedExperimentalKinds, true)) {
        $otherKinds[$entry->kind] = true;
    }
}

$otherKinds = array_keys($otherKinds);
sort($otherKinds);
$jobOrder = [...array_keys($jobRules), $fallbackJob];
$stableTable = [['Job', 'Surface', 'Kind', 'Owner', 'What it is for']];

foreach ($jobOrder as $job) {
    foreach ($stableByJob[$job] ?? [] as $entry) {
        $stableTable[] = [$job, '`' . str_replace('|', '\\|', $shortName($entry->identifier)) . '`', $entry->kind, sprintf('`%s`', $entry->ownerPackage), $entry->summary];
    }
}

$experimentalTable = [['Surface', 'Kind', 'Owner', 'Expected to stabilise by']];

usort($experimental, static fn (ExtensionSurfaceCatalogEntryData $a, ExtensionSurfaceCatalogEntryData $b): int => [$shortName($a->identifier), $a->id] <=> [$shortName($b->identifier), $b->id]);

foreach ($experimental as $entry) {
    $experimentalTable[] = [
        '`' . str_replace('|', '\\|', $shortName($entry->identifier)) . '`',
        $entry->kind,
        sprintf('`%s`', $entry->ownerPackage),
        in_array($shortName($entry->identifier), $plannedForStable, true) ? 'Planned, no date' : 'No plan',
    ];
}

$stability = implode(PHP_EOL, [
    '# Extension stability',
    '',
    sprintf(
        'The extension surface catalogue has %d entries: %d stable, %d experimental and %d internal. Generated from the [extension surface catalogue](extension-surface-catalog.md) by `scripts/build-extension-surface-catalog.php`; do not edit it by hand.',
        array_sum($counts),
        $counts['stable'],
        $counts['experimental'],
        $counts['internal'],
    ),
    '',
    'Build on a stable surface and it follows the deprecation promise in [Extension API versioning](extension-api-versioning.md). An experimental surface can change in a minor release, so depend on it only when you accept that. An internal surface is not an extension API.',
    '',
    '## Stable surfaces',
    '',
    ...$markdownTable($stableTable),
    '',
    '## Experimental registries and contracts',
    '',
    sprintf('Experimental surfaces of other kinds (%s) are listed in the full catalogue.', implode(', ', $otherKinds)),
    '',
    'A registry marked as planned works with contracts that may still be experimental: wait until both are stable before relying on the pair.',
    '',
    ...$markdownTable($experimentalTable),
    '',
]);

if (in_array('--check', $argv, true)) {
    $mismatches = [];

    foreach ([$jsonPath => $json, $markdownPath => $markdown, $stabilityPath => $stability] as $path => $expected) {
        if (! is_file($path) || file_get_contents($path) !== $expected) {
            $mismatches[] = str_replace($root . '/', '', $path);
        }
    }

    if ($mismatches !== []) {
        throw new RuntimeException('Extension surface catalogue is stale: ' . implode(', ', $mismatches));
    }

    fwrite(STDOUT, 'Extension surface catalogue is current.' . PHP_EOL);

    return;
}

file_put_contents($jsonPath, $json);
file_put_contents($markdownPath, $markdown);
file_put_contents($stabilityPath, $stability);
fwrite(STDOUT, 'Extension surface catalogue generated.' . PHP_EOL);
