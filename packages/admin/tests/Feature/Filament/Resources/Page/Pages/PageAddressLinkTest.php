<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Collection;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('pages');

beforeEach(function (): void {
    $this->actingAsAdmin();
});

/** @return array{Page, Language} */
function pageWithAddress(string $slug): array
{
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    $page = Page::factory()->recycle($language)->site($site)->withTranslations($language, [], slug: $slug)->published()->createOne();

    return [$page, $language];
}

function saveAddress(Page $page, string $slug): Testable
{
    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm([sprintf('translations.record-%d.meta.slug', $page->translations()->sole()->getKey()) => $slug])
        ->call('save')
        ->assertHasNoFormErrors();
}

/** The href of the address shown under the title, or null when it is plain text. */
function addressLink(Page $page): ?string
{
    $html = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful()->html();

    return preg_match('/<a\s+href="([^"]+)"[^>]*page-title-with-slug-link/', $html, $match) === 1 ? $match[1] : null;
}

/** The href of the small URL label under the "Edit page" heading, or null when it is plain text. */
function headingAddressLink(Page $page): ?string
{
    $html = (string) Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->instance()->getSubheading();

    expect($html)->toContain('>URL</span>');

    return preg_match('/<a\s+href="([^"]+)"[^>]*>\s*<span[^>]*>URL</', $html, $match) === 1 ? $match[1] : null;
}

it('opens the newest address from the link under the title, however often it changed', function (): void {
    [$page] = pageWithAddress('first');

    saveAddress($page, 'second');
    expect(addressLink($page))->toEndWith('/second');

    saveAddress($page, 'third');
    expect(addressLink($page))->toEndWith('/third');
});

it('says the old address already forwards, links to Redirects and asks for nothing', function (): void {
    [$page] = pageWithAddress('first');

    saveAddress($page, 'second');

    $notices = sentNotices();
    $notice = addressNotice($notices);

    expect($notices->map->getTitle())->not->toContain(__('capell-admin::message.url_changed'))
        ->and($notice->getTitle())->toBe('Address changed. The old one now sends people here.')
        ->and(PageUrl::query()->where('url', '/first')->where('type', 'redirect')->count())->toBe(1)
        ->and(data_get($notice->toArray(), 'actions.0.url'))->toBe(RedirectResource::getUrl('index'));
});

it('does not say people are sent to a page that is still a draft', function (): void {
    [$page] = pageWithAddress('first');
    PageSavedAction::run($page);
    $page->update(['visible_from' => PublishSentinel::draftValue()]);

    saveAddress($page, 'second');

    expect(addressNotice(sentNotices())->getTitle())->toBe('Address changed')
        ->and(PageUrl::query()->where('url', '/first')->where('type', 'redirect')->exists())->toBeTrue();
});

it('only says the address changed for a page that was never live', function (): void {
    [$page] = pageWithAddress('first');
    $page->update(['visible_from' => PublishSentinel::draftValue()]);
    PageSavedAction::run($page);

    saveAddress($page, 'second');

    $notices = sentNotices();
    expect($notices->map->getTitle())->not->toContain(__('capell-admin::message.url_changed'))
        ->and(addressNotice($notices)->getTitle())->toBe('Address changed')
        ->and(addressNotice($notices)->getActions())->toBe([])
        ->and(PageUrl::query()->where('type', 'redirect')->exists())->toBeFalse();
});

it('still offers a redirect for a live page under a draft when none was added', function (): void {
    config(['capell-redirects.auto_redirects.enabled' => false]);
    [$page, $language] = pageWithAddress('first');
    Page::factory()->recycle($language)->site($page->site)->parent($page)->withTranslations($language, [], slug: 'child')->published()->createOne();
    $page->update(['visible_from' => PublishSentinel::draftValue()]);
    PageSavedAction::run($page);

    saveAddress($page, 'second')->assertNotified(__('capell-admin::message.url_changed'));
});

it('leaves the link to Redirects out for someone who cannot open that screen', function (): void {
    [$page] = pageWithAddress('first');
    foreach (['View:Page', 'Update:Page', 'Publish:Page'] as $permission) {
        Permission::findOrCreate($permission);
    }

    $user = $this->createUserWithPermission(['View:Page', 'Update:Page', 'Publish:Page']);
    $user->assignedSiteIds = collect([$page->site_id]);
    $this->actingAs($user);

    saveAddress($page, 'second');

    expect(addressNotice(sentNotices())->getActions())->toBe([]);
});

it('counts the pages under it whose addresses changed as well', function (): void {
    [$page, $language] = pageWithAddress('first');
    Page::factory()->recycle($language)->site($page->site)->parent($page)->withTranslations($language, [], slug: 'child')->createOne();

    saveAddress($page, 'second');

    expect((string) addressNotice(sentNotices())->getBody())->toBe('The address of the page under it changed too.');
});

it('still offers a redirect when none was added', function (): void {
    config(['capell-redirects.auto_redirects.enabled' => false]);
    [$page] = pageWithAddress('first');

    saveAddress($page, 'second')->assertNotified(__('capell-admin::message.url_changed'));
});

/** @return Collection<string, Notification> */
function sentNotices(): Collection
{
    resolve(NotificationMailbox::class)->flush();
    $screen = new Notifications;
    $screen->mount();
    $screen->pullNotifications();

    return $screen->notifications->toBase();
}

/** @param  Collection<string, Notification>  $notices */
function addressNotice(Collection $notices): Notification
{
    return $notices->firstOrFail(static fn (Notification $notice): bool => $notice->getId() === 'address-changed');
}

it('shows the link as soon as the page is published from the editor, with no reload', function (): void {
    [$page] = pageWithAddress('open');
    $page->update(['visible_from' => PublishSentinel::draftValue()]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSeeHtml('page-title-with-slug-link hover');

    $editor->call('saveAndPublish')->assertHasNoFormErrors()->assertSeeHtml('page-title-with-slug-link hover');
});

it('links the address only while visitors can open the page', function (): void {
    [$page] = pageWithAddress('open');
    expect(addressLink($page))->toEndWith('/open')
        ->and(headingAddressLink($page))->toEndWith('/open');

    $hidden = [
        ['visible_from' => PublishSentinel::draftValue()],
        ['visible_from' => now()->addDay()],
        ['visible_from' => now()->subWeek(), 'visible_until' => now()->subDay()],
    ];

    foreach ($hidden as $dates) {
        $page->update($dates);
        expect(addressLink($page))->toBeNull()
            ->and(headingAddressLink($page))->toBeNull();
    }

    $page->update(['visible_until' => null]);
    PageUrl::query()->where('pageable_id', $page->getKey())->update(['status' => false]);
    expect(addressLink($page->refresh()))->toBeNull()
        ->and(headingAddressLink($page))->toBeNull();
});
