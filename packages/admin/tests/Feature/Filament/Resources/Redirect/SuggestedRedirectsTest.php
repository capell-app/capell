<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\SuggestedRedirectsTable;
use Capell\Admin\Filament\Resources\Redirects\Actions\SuggestedRedirectsAction;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Policies\RedirectPolicy;
use Capell\Core\Actions\Activity\RecordNotFoundActivityAction;
use Capell\Core\Actions\Redirects\ListRedirectSuggestionsAction;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectSuggestionDismissal;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('redirect');

beforeEach(function (): void {
    Gate::policy(PageUrl::class, RedirectPolicy::class);
    Permission::findOrCreate('ViewAny:PageUrl');
    ListRedirectSuggestionsAction::forget();
    // The banner is a panel render hook, registered when the panel boots.
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
});

/**
 * A site whose deleted pages visitors still reach: /old-pricing once belonged to the page now at
 * /plans-and-pricing, and /old-loop's only recommendation would loop through an existing redirect.
 *
 * @return array{Site, Language}
 */
function suggestedRedirectsAdminSite(): array
{
    $english = Language::query()->where('code', 'en')->first() ?? Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english])->createOne();
    $page = Page::factory()->site($site)->published()->createOne(['visible_until' => null]);
    PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => '/plans-and-pricing']);
    $record = resolve(RecordNotFoundActivityAction::class);

    foreach (['/old-pricing' => 3, '/old-team' => 1] as $url => $hits) {
        PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => $url])->delete();

        for ($i = 0; $i < $hits; $i++) {
            $record->execute($site, 'en', $url);
        }
    }

    return [$site, $english];
}

function suggestedRedirectKey(Site $site, Language $language, string $url): string
{
    return $site->getKey() . ':' . $language->getKey() . ':' . hash('xxh128', $url);
}

it('shows the suggestion count as a banner and a header action to people who can create redirects', function (): void {
    test()->actingAsAdmin();
    suggestedRedirectsAdminSite();

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->assertSee(trans_choice('capell-admin::redirect_suggestions.banner_title', 2, ['count' => 2]))
        ->assertActionVisible(SuggestedRedirectsAction::NAME)
        ->mountAction(SuggestedRedirectsAction::NAME)
        ->assertMountedActionModalSee(__('capell-admin::redirect_suggestions.heading'));
});

it('hides suggested redirects from people who cannot create redirects', function (): void {
    test()->actingAs(test()->createUserWithPermission('ViewAny:PageUrl'));
    suggestedRedirectsAdminSite();

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->assertDontSee(trans_choice('capell-admin::redirect_suggestions.banner_title', 2, ['count' => 2]))
        ->assertActionHidden(SuggestedRedirectsAction::NAME);

    Livewire::test(SuggestedRedirectsTable::class)->assertForbidden();
});

it('lists the busiest missing addresses with the page that used to own them', function (): void {
    test()->actingAsAdmin();
    [$site, $english] = suggestedRedirectsAdminSite();

    Livewire::test(SuggestedRedirectsTable::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([suggestedRedirectKey($site, $english, '/old-pricing'), suggestedRedirectKey($site, $english, '/old-team')], inOrder: true)
        ->assertSee('/plans-and-pricing')
        ->assertSee(__('capell-admin::redirect_suggestions.confidence', ['percent' => 95]));
});

it('creates the selected redirects in one go and leaves out one that would chain', function (): void {
    test()->actingAsAdmin();
    [$site, $english] = suggestedRedirectsAdminSite();
    // An older redirect still sends visitors to /old-team, so redirecting /old-team would make a chain.
    PageUrl::factory()->site($site)->language($english)->manualRedirect()->createOne(['url' => '/team', 'target_url' => '/old-team']);

    Livewire::test(SuggestedRedirectsTable::class)
        ->callTableBulkAction('createRedirects', [suggestedRedirectKey($site, $english, '/old-pricing'), suggestedRedirectKey($site, $english, '/old-team')])
        ->assertNotified(trans_choice('capell-admin::redirect_suggestions.created', 1, ['count' => 1]))
        ->assertDispatched('refresh-page')
        ->assertCanSeeTableRecords([suggestedRedirectKey($site, $english, '/old-team')])
        ->assertCanNotSeeTableRecords([suggestedRedirectKey($site, $english, '/old-pricing')]);

    $created = PageUrl::query()->where('site_id', $site->getKey())->where('url', '/old-pricing')->sole();

    expect($created->type)->toBe(UrlTypeEnum::Redirect)
        ->and($created->status_code)->toBe(RedirectStatusCodeEnum::Permanent)
        ->and($created->is_manual)->toBeTrue()
        ->and($created->status)->toBeTrue()
        ->and($created->target_url)->toBe('/plans-and-pricing')
        ->and(PageUrl::query()->where('site_id', $site->getKey())->where('url', '/old-team')->exists())->toBeFalse();
});

it('redirects an address to a page the editor chooses', function (): void {
    test()->actingAsAdmin();
    [$site, $english] = suggestedRedirectsAdminSite();
    $contact = Page::factory()->site($site)->published()->createOne(['visible_until' => null]);
    PageUrl::factory()->site($site)->language($english)->page($contact)->createOne(['url' => '/contact']);

    Livewire::test(SuggestedRedirectsTable::class)
        ->callAction(TestAction::make('chooseTarget')->table(suggestedRedirectKey($site, $english, '/old-team')), ['target_url' => '/contact'])
        ->assertHasNoFormErrors();

    expect(PageUrl::query()->where('site_id', $site->getKey())->where('url', '/old-team')->sole()->target_url)->toBe('/contact');
});

it('dismisses a suggestion so it does not come back', function (): void {
    test()->actingAsAdmin();
    [$site, $english] = suggestedRedirectsAdminSite();
    $key = suggestedRedirectKey($site, $english, '/old-team');

    Livewire::test(SuggestedRedirectsTable::class)
        ->callAction(TestAction::make('dismiss')->table($key))
        ->assertCanNotSeeTableRecords([$key]);

    expect(RedirectSuggestionDismissal::query()->where('site_id', $site->getKey())->where('url', '/old-team')->exists())->toBeTrue();

    // Still dismissed after more visits and with a fresh list.
    resolve(RecordNotFoundActivityAction::class)->execute($site, 'en', '/old-team');
    ListRedirectSuggestionsAction::forget();

    Livewire::test(SuggestedRedirectsTable::class)
        ->assertCanNotSeeTableRecords([$key])
        ->assertCanSeeTableRecords([suggestedRedirectKey($site, $english, '/old-pricing')]);
});
