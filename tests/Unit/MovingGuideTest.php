<?php

declare(strict_types=1);

/**
 * "Coming from another CMS" is the page a person moving a site reads. A link that names an importer opens
 * that importer's guide, and a command they copy carries no number that only one install ever had.
 */
it('sends a person moving a site to the importer, not to the guide for writing packages', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/getting-started/coming-from-another-cms.md');

    preg_match_all('/\[[^\]]*Importer[^\]]*\]\(([^)]+)\)/', $guide, $links);

    $toAuthoringGuide = array_values(array_filter($links[1], static fn (string $target): bool => str_ends_with($target, 'packages/README.md')));

    expect($toAuthoringGuide)->toBe([]);
});

it('prints no blueprint number that only one install had', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/getting-started/coming-from-another-cms.md');

    preg_match_all('/--type-id=\d+/', $guide, $literalIds);

    expect($literalIds[0])->toBe([]);
});
