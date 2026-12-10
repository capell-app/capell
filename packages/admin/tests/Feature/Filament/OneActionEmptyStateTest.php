<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Activities\Pages\ListActivities;
use Capell\Admin\Filament\Resources\BlockTemplates\Pages\ManageBlockTemplates;
use Capell\Admin\Filament\Resources\InboundWebhookEvents\Pages\ListInboundWebhookEvents;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

/** The text of the shared empty state block, so assertions cannot match the page header. */
function emptyStateText(Testable $component): string
{
    $html = $component->html();
    $start = strpos($html, 'data-capell-empty-state');

    expect($start)->not->toBeFalse('The list did not show the shared empty state.');

    $block = substr($html, (int) $start, 4000);

    return trim((string) preg_replace('/\s+/', ' ', strip_tags('<div ' . $block)));
}

it('shows one sentence and one button on an empty list', function (string $page, string $heading, ?string $button): void {
    $this->actingAsAdmin();
    $site = Site::factory()->createOne();
    session()->put('capell.current_site_id', $site->getKey());
    // A page type to create, so New page has something to offer.
    Blueprint::factory()->page()->createOne();
    // Creating the site above logs activity; the list under test must start empty.
    Activity::query()->delete();

    $component = Livewire::test($page)->assertSuccessful();
    $sentence = (string) __($heading);

    expect(emptyStateText($component))->toBe($button === null ? $sentence : $sentence . ' ' . $button);
})->with([
    'pages' => [ListPages::class, 'capell-admin::generic.no_pages_yet', 'New page'],
    'layouts' => [ListLayouts::class, 'capell-admin::generic.no_layouts', 'New layout'],
    'redirects' => [ManageRedirects::class, 'capell-admin::generic.no_redirects', 'New redirect'],
    'block templates' => [ManageBlockTemplates::class, 'capell-admin::generic.no_block_templates', 'New block template'],
    'media' => [ListMedia::class, 'capell-admin::media.empty_heading', null],
    'activity, which nobody creates' => [ListActivities::class, 'capell-admin::activity.no_activities', null],
    'webhook events, which arrive on their own' => [ListInboundWebhookEvents::class, 'capell-admin::inbound_webhooks.empty_heading', null],
]);

it('offers to clear a search that matches nothing and clears it on request', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->createOne();
    $page = Page::factory()->site($site)->withTranslations()->createOne();

    $component = Livewire::test(ListPages::class)
        ->searchTable('nothing-is-called-this')
        ->assertCanNotSeeTableRecords([$page]);

    expect(emptyStateText($component))->toBe(__('capell-admin::generic.empty_list_narrowed') . ' ' . __('capell-admin::button.clear_search_and_filters'));

    $component
        ->callAction(TestAction::make('clear_search_and_filters')->table())
        ->assertCanSeeTableRecords([$page]);
});

it('treats a filter away from its default as a narrowed list', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->createOne();
    Page::factory()->site($site)->withTranslations()->createOne(['visible_from' => now()->subDay()]);

    $component = Livewire::test(ListPages::class)
        ->filterTable('publish_status', PublishVisibilityStateEnum::draft->value);

    expect(emptyStateText($component))->toBe(__('capell-admin::generic.empty_list_narrowed') . ' ' . __('capell-admin::button.clear_search_and_filters'));
});

it('offers no button the person cannot use', function (): void {
    // Catches: an editor with no site being prompted to create a page they cannot create.
    foreach (['ViewAny:Page', 'View:Page', 'Create:Page'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    Site::factory()->createOne();

    $this->actingAs($this->createUserWithPermission(['ViewAny:Page', 'View:Page', 'Create:Page']));

    $component = Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertActionHidden('create');

    // One sentence that says why and who to ask, and no button.
    expect(emptyStateText($component))->toBe('You have no site yet, so ask an Administrator to give you one');
});
