<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

it('links to the page only while visitors can open it', function (DateTimeInterface $visibleFrom, ?DateTimeInterface $visibleUntil, bool $isLinked): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations($site->siteDomains->first()->language)->createOne([
        'visible_from' => $visibleFrom,
        'visible_until' => $visibleUntil,
    ]);
    $address = $page->pageUrl->fullUrl();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $subheading = (string) $editor->instance()->getSubheading();

    expect(str_contains($subheading, 'href="' . $address . '"'))->toBe($isLinked);

    $editor->callAction($isLinked ? 'save' : 'saveDraft')->assertHasNoFormErrors();
    resolve(NotificationMailbox::class)->flush();
    $sent = new Notifications;
    $sent->mount();
    $sent->pullNotifications();

    $messages = json_encode($sent->notifications->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    expect($sent->notifications)->toHaveCount(1)
        ->and(str_contains($messages, $address))->toBe($isLinked);
})->with([
    'live' => [now()->subDay(), null, true],
    'draft' => [PagePublishSentinel::draftValue(), null, false],
    'unpublished' => [now()->subMonth(), now()->subDay(), false],
]);

it('tells the publish panel which kind of record was saved', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => PagePublishSentinel::draftValue()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('saveDraft')
        ->assertDispatched('page-editor-saved', pageId: (int) $page->getKey(), recordClass: Page::class);
});
