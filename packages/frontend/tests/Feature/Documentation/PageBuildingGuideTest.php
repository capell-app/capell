<?php

declare(strict_types=1);

function pageBuildingGuideRepositoryPath(string $path): string
{
    return dirname(__DIR__, 5) . '/' . $path;
}

function pageBuildingGuideContents(string $path): string
{
    $contents = file_get_contents(pageBuildingGuideRepositoryPath($path));

    expect($contents)->not->toBeFalse();

    return (string) $contents;
}

it('documents every supported page-building path and the page view boundary', function (): void {
    $guide = pageBuildingGuideContents('docs/getting-started/building-pages.md');

    expect($guide)
        ->toContain('## Basic HTML content')
        ->toContain('## Structured content blocks')
        ->toContain('## Layout Builder widgets')
        ->toContain('## Custom Blade rendering')
        ->toContain('[Layout Builder blocks documentation](https://docs.capell.app/packages/layout-builder/custom-blocks)')
        // A page has no view of its own to name: a layout of its own is the way.
        ->toMatch('/no page-level `view_file`/i')
        ->toContain('`master_file`')
        ->toContain('`layout_file`');
});

it('links into the guide from the canonical documentation paths', function (): void {
    $readme = pageBuildingGuideContents('README.md');
    $documentationIndex = pageBuildingGuideContents('docs/README.md');
    $firstPageGuide = pageBuildingGuideContents('docs/getting-started/create-your-first-page.md');
    $frontendIndex = pageBuildingGuideContents('docs/frontend/index.md');

    expect($readme)->toContain('[Create your first page](docs/getting-started/create-your-first-page.md)')
        ->and($documentationIndex)->toMatch('/\\|\\s*Build and edit a site\\s*\\|[^\\n]*\\[choose a page-building path\\]\\(getting-started\\/building-pages\\.md\\)/')
        ->and($firstPageGuide)->toContain('[Build a page](building-pages.md)')
        ->and($frontendIndex)->toContain('[Build a page](../getting-started/building-pages.md)');
});

it('keeps the guide illustration and documented screenshot capture available', function (): void {
    $guide = pageBuildingGuideContents('docs/getting-started/building-pages.md');

    $paths = [
        'docs/images/generated/page-building-continuum.webp',
        'docs/images/generated/page-building-blocks-editor.png',
    ];

    foreach ($paths as $path) {
        expect(pageBuildingGuideRepositoryPath($path))->toBeFile();
        expect($guide)->toContain('../' . str_replace('docs/', '', $path));
    }
});

it('declares deterministic screenshot provenance for guide-owned captures', function (): void {
    $manifest = json_decode(
        pageBuildingGuideContents('docs/screenshots.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $entries = collect($manifest['entries'] ?? [])->keyBy('id');

    $expectedEntries = [
        'page-building-blocks-editor' => [
            'output' => 'docs/images/generated/page-building-blocks-editor.png',
            'target' => 'PageResource/EditPage',
            'url' => '/screenshot-fixtures/page-building-blocks-editor',
            'waitFor' => '.fi-fo-builder',
            'interactions' => null,
        ],
    ];

    foreach ($expectedEntries as $id => $expectedEntry) {
        $entry = $entries->get($id);

        expect($entry)
            ->not->toBeNull()
            ->and($entry['docsPage'] ?? null)->toBe('docs/getting-started/building-pages.md')
            ->and($entry['surface'] ?? null)->toBe('admin')
            ->and($entry['targetType'] ?? null)->toBe('admin-surface')
            ->and($entry['scenario'] ?? null)->toBe('admin-form')
            ->and($entry['colorSchemes'] ?? null)->toBe(['light'])
            ->and($entry['required'] ?? false)->toBeTrue()
            ->and($entry['target'] ?? null)->toBe($expectedEntry['target'])
            ->and($entry['url'] ?? null)->toBe($expectedEntry['url'])
            ->and($entry['waitFor'] ?? null)->toBe($expectedEntry['waitFor'])
            ->and($entry['output'] ?? null)->toBe($expectedEntry['output'])
            ->and(pageBuildingGuideRepositoryPath($expectedEntry['output']))->toBeFile()
            ->and($entry['notes'] ?? '')->not->toBeEmpty()
            ->and($entry['useCase'] ?? '')->not->toBeEmpty()
            ->and($entry['interactions'] ?? null)->toBe($expectedEntry['interactions']);
    }
});
