<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * A list may name only pages a visitor can open. Every file that reads live pages from the database is here once:
 * with the check it asks, or under the reason why it lists nothing to a visitor. A new one fails this test until
 * somebody has decided which of the two it is.
 */
const PAGE_LISTS_ASK = [
    'core/src/Actions/Agent/BrowsePublicSiteMapAction.php' => 'PageUrlsArePubliclyReadableAction::run(',
    'frontend/src/Actions/ListPagesAction.php' => 'ListedPages::class',
    'frontend/src/Support/Cache/PageHydrator.php' => 'ListedPages::class',
    'frontend/src/Support/Loader/ListedPages.php' => 'filtersLists(',
    'frontend/src/Support/Loader/PageLoader.php' => 'ListedPages::class',
];

const PAGE_READS_THAT_LIST_NOTHING = [
    'One page, for the visitor who asked for its address.' => [
        'core/src/Actions/ResolveFirstPageByTypeAction.php',
        'core/src/Actions/ResolvePublicPageByUrlAction.php',
        'frontend/src/Actions/ResolvePublicPageRequestAction.php',
    ],
    'The address of the one demo home page, for the person who runs the installer.' => ['core/src/Actions/Install/ResolveInstallDemoUrlAction.php'],
    'Fills pages that a list has already chosen.' => ['frontend/src/Support/Cache/PageModelCache.php'],
    'Goes over every page to write its own file, and asks for each file.' => ['frontend/src/Actions/GenerateStaticPageArtifactsAction.php'],
    'Only for an editor in the admin.' => ['core/src/Actions/Redirects/SuggestRedirectTargetAction.php'],
    'The scope itself, and the relations built from it.' => ['core/src/Models/Concerns/HasPublishDates.php', 'core/src/Models/Page.php'],
];

it('has every place that reads live pages ask whether a list may name them', function (): void {
    $packages = dirname(__DIR__, 3);
    $found = [];

    foreach ((new Finder)->files()->in([$packages . '/core/src', $packages . '/frontend/src'])->name('*.php')->contains('publishedDate()') as $file) {
        $found[] = str($file->getRealPath())->after(realpath($packages) . '/')->toString();
    }

    sort($found);
    $known = [...array_keys(PAGE_LISTS_ASK), ...array_merge(...array_values(PAGE_READS_THAT_LIST_NOTHING))];
    sort($known);

    expect($found)->toBe($known);

    foreach (PAGE_LISTS_ASK as $file => $check) {
        expect(file_get_contents($packages . '/' . $file))->toContain($check);
    }
});
