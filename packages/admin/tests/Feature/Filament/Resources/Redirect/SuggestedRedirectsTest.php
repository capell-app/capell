<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\SuggestedRedirectsTable;
use Capell\Admin\Filament\Resources\Redirects\Actions\SuggestedRedirectsAction;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Policies\RedirectPolicy;
use Capell\Core\Actions\Activity\RecordNotFoundActivityAction;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('redirect');

beforeEach(function (): void {
    Gate::policy(PageUrl::class, RedirectPolicy::class);
    Permission::findOrCreate('ViewAny:PageUrl');
});

/**
 * A site whose deleted pages visitors still reach: /old/pricing and /team/old-pricing share the
 * slug of the published page /plans/pricing.
 *
 * @return array{Site, Language}
 */
function suggestedRedirectsAdminSite(): array
{
    $english = Language::query()->where('code', 'en')->first() ?? Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english])->createOne();
    $page = Page::factory()->site($site)->published()->createOne(['visible_until' => null]);
    PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => '/plans/pricing']);
    $record = resolve(RecordNotFoundActivityAction::class);

    foreach (['/old/pricing' => 3, '/team/old-pricing' => 2, '/team/pricing' => 1] as $url => $hits) {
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

it('offers suggested redirects on the Redirects page to people who can create redirects', function (): void {
    test()->actingAsAdmin();
    suggestedRedirectsAdminSite();

    Livewire::test(ManageRedirects::class)
        ->assertActionVisible(SuggestedRedirectsAction::NAME)
        ->mountAction(SuggestedRedirectsAction::NAME)
        ->assertMountedActionModalSee(__('capell-admin::redirect_suggestions.description'));
});

it('hides suggested redirects from people who cannot create redirects', function (): void {
    test()->actingAs(test()->createUserWithPermission('ViewAny:PageUrl'));

    Livewire::test(ManageRedirects::class)->assertActionHidden(SuggestedRedirectsAction::NAME);
    Livewire::test(SuggestedRedirectsTable::class)->assertForbidden();
});

it('lists the busiest missing addresses with their suggested targets', function (): void {
    test()->actingAsAdmin();
    [$site, $english] = suggestedRedirectsAdminSite();

    Livewire::test(SuggestedRedirectsTable::class)
        ->assertCanSeeTableRecords([
            suggestedRedirectKey($site, $english, '/old/pricing'),
            suggestedRedirectKey($site, $english, '/team/old-pricing'),
            suggestedRedirectKey($site, $english, '/team/pricing'),
        ], inOrder: true)
        ->assertSee('/plans/pricing');
});

it('creates one suggested redirect from its row', function (): void {
    test()->actingAsAdmin();
    [$site, $english] = suggestedRedirectsAdminSite();

    Livewire::test(SuggestedRedirectsTable::class)
        ->callAction(TestAction::make('createRedirect')->table(suggestedRedirectKey($site, $english, '/old/pricing')))
        ->assertNotified(trans_choice('capell-admin::redirect_suggestions.created', 1, ['count' => 1]))
        ->assertCanNotSeeTableRecords([suggestedRedirectKey($site, $english, '/old/pricing')]);

    $created = PageUrl::query()->where('site_id', $site->getKey())->where('url', '/old/pricing')->sole();

    expect($created->type)->toBe(UrlTypeEnum::Redirect)
        ->and($created->status_code)->toBe(RedirectStatusCodeEnum::Permanent)
        ->and($created->is_manual)->toBeTrue()
        ->and($created->target_url)->toBe('/plans/pricing');
});

it('creates the selected redirects and leaves out one that would chain', function (): void {
    test()->actingAsAdmin();
    [$site, $english] = suggestedRedirectsAdminSite();
    // An older redirect still sends visitors to /team/pricing, so redirecting it would make a chain.
    PageUrl::factory()->site($site)->language($english)->manualRedirect()->createOne(['url' => '/staff', 'target_url' => '/team/pricing']);

    Livewire::test(SuggestedRedirectsTable::class)
        ->callTableBulkAction('createSelected', [
            suggestedRedirectKey($site, $english, '/old/pricing'),
            suggestedRedirectKey($site, $english, '/team/pricing'),
        ])
        ->assertNotified(trans_choice('capell-admin::redirect_suggestions.created', 1, ['count' => 1]))
        ->assertDispatched('refresh-page');

    expect(PageUrl::query()->where('site_id', $site->getKey())->where('url', '/old/pricing')->sole()->target_url)->toBe('/plans/pricing')
        ->and(PageUrl::query()->where('site_id', $site->getKey())->where('url', '/team/pricing')->exists())->toBeFalse();
});
