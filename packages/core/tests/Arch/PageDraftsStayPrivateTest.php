<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/**
 * Visitors, search engines, feeds and AI copies are served from Frontend and from Core's public reads. None of that
 * may know that drafts exist. A new use of the draft in Core has to be named here, so that somebody looks at it.
 */
it('keeps page drafts out of everything visitors are served from', function (): void {
    $packages = dirname(__DIR__, 3);
    $uses = [];

    foreach (['core', 'frontend'] as $package) {
        foreach ([$packages . '/' . $package . '/src', $packages . '/' . $package . '/resources'] as $directory) {
            foreach (File::isDirectory($directory) ? File::allFiles($directory) : [] as $file) {
                if (preg_match('/\bPageDraft(s|Part|Parts)?\b|\bpage_drafts\b/', $file->getContents()) === 1) {
                    $uses[] = $package . '/' . str_replace($packages . '/' . $package . '/', '', $file->getPathname());
                }
            }
        }
    }

    sort($uses);

    expect($uses)->toBe([
        'core/src/Actions/EditorScratchDrafts/PruneEditorScratchDraftsAction.php',
        // Names the pages whose changes still wait, to the person who exports; nothing of a draft goes in the spec.
        'core/src/Actions/ExportSiteSpecAction.php',
        'core/src/Actions/PageDrafts/DiscardPageDraftAction.php',
        'core/src/Actions/PageDrafts/LockPageDraftAction.php',
        'core/src/Actions/PageDrafts/PrunePageDraftsAction.php',
        'core/src/Actions/PageDrafts/SavePageDraftAction.php',
        'core/src/Contracts/PageDrafts/PageDraftPart.php',
        'core/src/Exceptions/PageDraftSavedMeanwhileException.php',
        'core/src/Models/Concerns/HasPublishDates.php',
        'core/src/Models/PageDraft.php',
        'core/src/Providers/CapellServiceProvider.php',
        'core/src/Support/Bootstrap/EventSourcingBootstrapper.php',
        'core/src/Support/EditorScratchDrafts/PrunesUnusedDraftFiles.php',
        'core/src/Support/PageDrafts/PageDraftParts.php',
    ]);
});
