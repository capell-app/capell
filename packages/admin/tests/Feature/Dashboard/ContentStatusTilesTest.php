<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildDashboardContentTilesAction;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ContentStatusWidget;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

final class UnreadMessagesTileContributor implements DashboardContentCountContributor
{
    public function counts(Authenticatable $actor, ?int $siteId): array
    {
        return [new DashboardContentCountData('unread-messages', 'Unread messages', 4, 'https://example.org/messages', 40)];
    }
}

final class ThrowingTileContributor implements DashboardContentCountContributor
{
    public function counts(Authenticatable $actor, ?int $siteId): array
    {
        throw new RuntimeException('broken');
    }
}

/** @return array<string, DashboardContentCountData> */
function contentTiles(?int $siteId = null): array
{
    return collect(resolve(BuildDashboardContentTilesAction::class)->handle(test()->authenticatedUser(), $siteId, null))->keyBy('key')->all();
}

it('counts published and draft pages and links each tile to its filtered page list', function (): void {
    // Catches: tiles that count the wrong state or link to an unfiltered list.
    $this->actingAsAdmin();
    $site = Site::factory()->createOne();
    Page::factory()->createOne(['site_id' => $site->id, 'visible_from' => now()->subDay()]);
    Page::factory()->count(2)->create(['site_id' => $site->id, 'visible_from' => PublishSentinel::draftValue()]);

    $tiles = contentTiles($site->id);

    expect($tiles['published']->count)->toBe(1)
        ->and($tiles['drafts']->count)->toBe(2)
        ->and($tiles['drafts']->url)->toContain('publish_status')->toContain('draft')
        ->and($tiles['published']->url)->toContain('published')
        ->and($tiles)->not->toHaveKey('in-review');
});

it('leaves system pages out of the count, as the list it links to does', function (): void {
    // Catches: a Published tile that counts the Not found and Maintenance pages every site has, so it
    // reads higher than the list it opens.
    $this->actingAsAdmin();
    $site = Site::factory()->createOne();
    Page::factory()->createOne(['site_id' => $site->id, 'visible_from' => now()->subDay()]);
    $system = Blueprint::factory()->group(BlueprintGroupEnum::System->value)->createOne();
    Page::factory()->createOne(['site_id' => $site->id, 'blueprint_id' => $system->id, 'visible_from' => now()->subDay()]);

    $published = contentTiles($site->id)['published'];

    expect($published->count)->toBe(1)
        ->and($published->url)->toContain('site_id');
});

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

dataset('permission team in effect', ['site A' => ['a'], 'site B' => ['b']]);

it('shows a person with a role on one site only that site, with nothing from another', function (string $team): void {
    // Catches: tiles that count or link pages of a site the person holds no page role on.
    $siteA = Site::factory()->createOne();
    $siteB = Site::factory()->createOne();
    $actor = RealSiteScopedAdminResourceUser::query()->create(['name' => 'Editor', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($siteA->id);
    Role::findOrCreate('tiles-site-a', 'web')->givePermissionTo(Permission::findOrCreate('ViewAny:Page', 'web'));
    $actor->assignRoleForSite($siteA, 'tiles-site-a');
    Page::factory()->count(2)->create(['site_id' => $siteA->id, 'visible_from' => PublishSentinel::draftValue()]);
    Page::factory()->createOne(['site_id' => $siteA->id, 'visible_from' => now()->subDay()]);
    Page::factory()->count(5)->create(['site_id' => $siteB->id, 'visible_from' => PublishSentinel::draftValue()]);
    Page::factory()->count(4)->create(['site_id' => $siteB->id, 'visible_from' => now()->subDay()]);
    $registrar->setPermissionsTeamId(($team === 'a' ? $siteA : $siteB)->id);
    $this->actingAs($actor);

    $all = collect(resolve(BuildDashboardContentTilesAction::class)->handle($actor, null, null))->keyBy('key');
    $other = collect(resolve(BuildDashboardContentTilesAction::class)->handle($actor, $siteB->id, null))->keyBy('key');

    // Whatever team the request happens to be in, site B's 5 drafts and 4 published pages never count,
    // whether all sites or site B itself is selected.
    expect($all->get('drafts')->count ?? 0)->toBeLessThanOrEqual(2)
        ->and($all->get('published')->count ?? 0)->toBeLessThanOrEqual(1)
        ->and($other)->not->toHaveKey('drafts')->not->toHaveKey('published');

    if ($team === 'a') {
        expect($all->get('drafts')?->count)->toBe(2)->and($all->get('published')?->count)->toBe(1);
    }
})->with('permission team in effect');

it('shows an in-review tile only where a review feature reports it, linking to its queue', function (): void {
    $this->actingAsAdmin();
    $this->app->instance(DashboardApprovalsDataProvider::class, new class implements DashboardApprovalsDataProvider
    {
        public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
        {
            return new DashboardApprovalsData(true, true, true, 0, 3, 'https://example.org/review', []);
        }
    });

    expect(contentTiles()['in-review']->count)->toBe(3)
        ->and(contentTiles()['in-review']->url)->toBe('https://example.org/review');
});

it('adds installed features tiles in order and skips a contributor that throws', function (): void {
    $this->actingAsAdmin();
    Site::factory()->createOne();
    app()->tag([ThrowingTileContributor::class, UnreadMessagesTileContributor::class], DashboardContentCountContributor::TAG);

    expect(array_keys(contentTiles()))->toBe(['published', 'drafts', 'unread-messages']);

    Livewire::test(ContentStatusWidget::class)
        ->assertSeeHtml('data-content-tile="unread-messages"')
        ->assertSee('Unread messages')
        ->assertSeeHtml('href="https://example.org/messages"');
});

it('shows no page tiles to someone who cannot view pages', function (): void {
    // Catches: tiles that leak counts to a person without page access.
    $user = $this->createUser();
    $this->actingAs($user);

    expect(contentTiles())->not->toHaveKey('published')->not->toHaveKey('drafts');
});
