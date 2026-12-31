<?php

declare(strict_types=1);

use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\GetPageUrlPathAction;
use Capell\Core\Actions\ResolvePublicPageByUrlAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('admin');

/*
 * A page at /old-boats, saved, then moved to /lake-boats and translated into German.
 * Bringing the old words back must not take the address visitors use now, or the German page.
 */
beforeEach(function (): void {
    test()->actingAsAdmin();

    $this->page = Page::factory()->createOne();
    $this->english = $this->page->site->language;
    $this->german = Language::factory()->createOne(['name' => 'German', 'code' => 'de']);
    $words = Translation::factory()->translatable($this->page)->language($this->english)->slug('old-boats')
        ->createOne(['title' => 'Old words']);
    saveVersionOf($this->page);
    $this->version = PageRevision::query()->where('page_uuid', $this->page->uuid)
        ->where('version', resolve(RollbackService::class)->currentVersion($this->page->uuid))
        ->firstOrFail();

    $words->refresh()->update(['title' => 'New words', 'meta' => [...(array) $words->meta, 'slug' => 'lake-boats']]);
    Translation::factory()->translatable($this->page)->language($this->german)->slug('seeboote')->createOne(['title' => 'Seeboote']);
    saveVersionOf($this->page);
});

function saveVersionOf(Page $page): void
{
    $page->refresh()->load(['translations', 'pageUrls'])->save();
}

/** @param  array<string, bool>  $choices */
function restoreVersionWith(Page $page, PageRevision $version, array $choices = []): Testable
{
    return Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $page->fresh(), 'pageClass' => EditPage::class])
        ->callAction(TestAction::make('rollback')->table($version), $choices)
        ->assertHasNoFormErrors()
        ->assertDispatched('page-version-restored');
}

/** What a visitor meets at an address: the page's title, where they are sent, or nothing. */
function visitorAt(Page $page, Language $language, string $address): string
{
    $redirect = PageUrl::query()->where('language_id', $language->getKey())->where('url', $address)
        ->where('type', UrlTypeEnum::Redirect)->enabled()->first();
    $found = ResolvePublicPageByUrlAction::run($page->site, $language, $address);

    if ($found->page !== null && $found->fields?->url === $address) {
        return (string) $page->translations()->where('language_id', $language->getKey())->value('title');
    }

    return $redirect === null ? 'nothing' : 'sent to ' . $redirect->target_url;
}

it('brings back the words and keeps the address and the languages added since', function (): void {
    restoreVersionWith($this->page, $this->version);

    expect(visitorAt($this->page, $this->english, '/lake-boats'))->toBe('Old words')
        ->and(visitorAt($this->page, $this->german, '/seeboote'))->toBe('Seeboote');
});

it('brings back the old address when ticked, and sends visitors of the present one on to it', function (): void {
    restoreVersionWith($this->page, $this->version, ['restore_address' => true]);

    expect(visitorAt($this->page, $this->english, '/old-boats'))->toBe('Old words')
        ->and(visitorAt($this->page, $this->english, '/lake-boats'))->toBe('sent to /old-boats')
        // No redirect is left at the address that came back.
        ->and(PageUrl::query()->where('url', '/old-boats')->where('type', UrlTypeEnum::Redirect)->exists())->toBeFalse()
        ->and(visitorAt($this->page, $this->german, '/seeboote'))->toBe('Seeboote');
});

it('removes the languages added since only when ticked', function (): void {
    restoreVersionWith($this->page, $this->version, ['remove_added_languages' => true]);

    expect(visitorAt($this->page, $this->english, '/lake-boats'))->toBe('Old words')
        ->and($this->page->translations()->where('language_id', $this->german->getKey())->exists())->toBeFalse()
        ->and(visitorAt($this->page, $this->german, '/seeboote'))->toBe('nothing');
});

it('offers both choices in the window, unticked', function (): void {
    Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $this->page->fresh(), 'pageClass' => EditPage::class])
        ->mountAction(TestAction::make('rollback')->table($this->version))
        ->assertMountedActionModalSee([
            __('capell-admin::event-sourcing.restore_old_address', ['address' => '/old-boats']),
            __('capell-admin::event-sourcing.restore_remove_languages', ['languages' => 'German']),
        ])
        ->assertSchemaStateSet(['restore_address' => false, 'remove_added_languages' => false]);
});

it('does not take a page offline that visitors can open', function (): void {
    $draft = Page::factory()->createOne(['visible_from' => now()->addYears(100)]);
    Translation::factory()->translatable($draft)->language($draft->site->language)->slug('pier')->createOne(['title' => 'Draft words']);
    saveVersionOf($draft);
    $version = PageRevision::query()->where('page_uuid', $draft->uuid)
        ->where('version', resolve(RollbackService::class)->currentVersion($draft->uuid))
        ->firstOrFail();
    $draft->refresh()->update(['visible_from' => now()->subDay()]);
    saveVersionOf($draft);
    $draft->translations()->firstOrFail()->update(['title' => 'Live words']);
    saveVersionOf($draft);

    restoreVersionWith($draft, $version);

    expect(visitorAt($draft, $draft->site->language, '/pier'))->toBe('Draft words');
});

it('says that a hidden page goes live before it is restored', function (): void {
    $this->page->refresh()->update(['visible_from' => now()->addYears(100)]);

    Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $this->page->fresh(), 'pageClass' => EditPage::class])
        ->mountAction(TestAction::make('rollback')->table($this->version))
        ->assertMountedActionModalSee(__('capell::message.version_goes_live'))
        ->assertMountedActionModalSee(__('capell-admin::event-sourcing.live_straight_away'))
        ->assertMountedActionModalDontSee(__('capell-admin::event-sourcing.not_published'));
});

it('gives a language brought back an address with one slash, whatever its parent address starts with', function (): void {
    $both = PageRevision::query()->where('page_uuid', $this->page->uuid)
        ->where('version', resolve(RollbackService::class)->currentVersion($this->page->uuid))
        ->firstOrFail();
    $this->page->translations()->where('language_id', $this->german->getKey())->firstOrFail()->delete();
    $this->page->pageUrls()->where('language_id', $this->german->getKey())->delete();
    saveVersionOf($this->page);
    // As an article's parent address is under its blog page.
    app()->instance(GetPageUrlPathAction::class, new class
    {
        public function handle(): string
        {
            return '//blog';
        }
    });

    restoreVersionWith($this->page, $both);

    expect($this->page->pageUrls()->where('language_id', $this->german->getKey())->whereNull('type')->sole()->url)->toBe('/blog/seeboote');
});
