<?php

declare(strict_types=1);

use Dom\Element;
use Dom\HTMLDocument;

/** @param array<string, mixed> $config */
function contentLockNotice(array $config = []): HTMLDocument
{
    return HTMLDocument::createFromString(view('capell-admin::components.content-lock-heartbeat', [
        'config' => ['pageId' => 7, ...$config],
    ])->render(), LIBXML_NOERROR);
}

/** @return list<string> */
function contentLockNoticeTexts(HTMLDocument $page, string $selector): array
{
    return array_map(
        static fn (Element $element): string => mb_trim((string) preg_replace('/\s+/', ' ', (string) $element->textContent)),
        iterator_to_array($page->querySelectorAll($selector), false),
    );
}

it('has words on every button and names its text box before any script runs', function (array $config): void {
    $page = contentLockNotice($config);
    $buttons = contentLockNoticeTexts($page, 'button');

    expect($buttons)->not->toBeEmpty()
        ->and($buttons)->each->not->toBe('')
        ->and(contentLockNoticeTexts($page, 'textarea:not([aria-label]), textarea[aria-label=""]'))->toBe([]);
})->with([
    'the page editor' => [['contentLockTakeoverLabel' => 'Take over editing', 'reloadLabel' => 'Reload the page']],
    'an editor that names no labels' => [[]],
]);

it('offers a reload and nothing else when the script is older than the page', function (): void {
    $page = contentLockNotice();
    $notice = '[data-capell-content-lock-outdated]';

    expect(contentLockNoticeTexts($page, $notice . ' button'))->toBe([__('capell-admin::button.reload_page')])
        ->and(contentLockNoticeTexts($page, $notice . ' textarea'))->toBe([])
        ->and(implode('', contentLockNoticeTexts($page, $notice)))->toContain(__('capell-admin::message.content_lock_outdated'));
});

it('offers to copy the text to somebody who is no longer signed in', function (): void {
    expect(contentLockNoticeTexts(contentLockNotice(), '[x-show="heartbeatUnavailable && signedOut"] [data-capell-copy-my-text]'))
        ->toBe([__('capell-admin::button.copy_my_text')]);
});

it('reads out that somebody else is editing the page', function (): void {
    $spoken = contentLockNoticeTexts(contentLockNotice(), '[role="alert"][x-show*="readOnly"]:not([data-capell-content-lock-outdated])');

    expect($spoken)->toHaveCount(1)
        ->and($spoken[0])->toContain(__('capell-admin::message.content_lock_read_only'));
});

it('gives every notice an icon', function (): void {
    $page = contentLockNotice();

    expect(contentLockNoticeTexts($page, '.fi-callout'))->not->toBeEmpty()
        ->and(contentLockNoticeTexts($page, '.fi-callout:not(:has(.fi-callout-icon))'))->toBe([]);
});
