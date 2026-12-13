<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildDashboardContentTilesAction;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ContentStatusWidget;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Livewire\Livewire;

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

it('counts what the linked list shows and links to the selected site only', function (): void {
    // Catches: a tile that counts system pages the list hides, or opens a list of every site.
    $this->actingAsAdmin();
    $site = Site::factory()->createOne();
    Page::factory()->createOne(['site_id' => $site->id, 'visible_from' => now()->subDay()]);

    $published = contentTiles($site->id)['published'];

    expect($published->count)->toBe(PageResource::listKitQuery()->where('site_id', $site->id)->published()->count())
        ->and($published->url)->toContain('site_id');
});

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
