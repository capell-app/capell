<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\Page\LayoutSelect;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Fixtures\Livewire as FormLivewire;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

it('layout select search ordering binds user supplied search text', function (): void {
    test()->actingAsAdmin();
    $layout = Layout::factory()->createOne(['name' => 'Hero layout', 'site_id' => null]);
    $component = LayoutSelect::make('layout_id');
    mountLayoutSelectForSiteTest($component);
    $search = "Hero' THEN 1 ELSE 1 END; DROP TABLE layouts; --";

    DB::enableQueryLog();
    DB::flushQueryLog();
    $results = $component->getSearchResults($search);
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    expect($results)->toBe([])
        ->and(mb_strtolower($queries->pluck('query')->implode(' ')))->not->toContain('then 1 else 1')
        ->not->toContain('drop table')
        ->and($queries->pluck('bindings')->flatten()->all())->toContain(mb_strtolower($search))
        ->and($component->getSearchResults('hero'))->toHaveKey($layout->id);
});

it('layout select does not preload every layout option into page edit payloads', function (): void {
    $component = LayoutSelect::make('layout_id');

    expect($component->isPreloaded())->toBeFalse();
});

it('shows a layout option as its name and page count, without a preview image', function (): void {
    Storage::fake('public');

    $component = LayoutSelect::make('layout_id');
    $layout = Layout::factory()->createOne([
        'name' => 'Landing layout',
        'admin' => [
            'generated_preview_image' => 'generated-layout-previews/layout-preview.png',
        ],
    ]);
    $layout->setAttribute('pages_count', 3);

    expect($component->getOptionLabelFromRecord($layout))
        ->toContain('Landing layout')
        ->not->toContain('layout-preview.png')
        ->not->toContain('<img')
        // Under the field is only the line that says who uses the layout.
        ->and(layoutSelectChildComponents($component))
        ->toHaveCount(1)
        ->each->toBeInstanceOf(Text::class);
});

it('marks disabled and unused layouts in select options', function (): void {
    test()->actingAsAdmin();

    $component = LayoutSelect::make('layout_id');
    $layout = Layout::factory()->createOne(['status' => false]);
    $layout->setAttribute('pages_count', 0);

    expect($component->getOptionLabelFromRecord($layout))
        ->toContain(__('capell-admin::form.disabled'))
        ->toContain(__('capell-admin::table.layout_usage_unused'));
});

it('keeps the actor-visible usage count without marking it as globally authoritative', function (): void {
    $layout = Layout::factory()->createOne(['status' => true, 'site_id' => null]);
    $assignedSite = Site::factory()->createOne();
    $hiddenSite = Site::factory()->createOne();
    Page::factory()->site($assignedSite)->layout($layout)->createOne();
    Page::factory()->count(2)->site($hiddenSite)->layout($layout)->create();

    test()->actingAs(ScopedAdminUser::make(collect([$assignedSite->getKey()])));

    $component = LayoutSelect::make('layout_id');
    mountLayoutSelectForSiteTest($component, ['site_id' => $assignedSite->getKey()]);

    expect($component->getSearchResults('')[$layout->getKey()] ?? null)
        ->toContain('Pages: 1')
        ->not->toContain(__('capell-admin::table.layout_usage_unused'));
});

it('does not run a fallback usage query while rendering an option without the selected aggregate', function (): void {
    $component = LayoutSelect::make('layout_id');
    $layout = Layout::factory()->createOne();

    DB::enableQueryLog();
    $component->getOptionLabelFromRecord($layout);

    expect(collect(DB::getQueryLog())->pluck('query')->implode(' '))
        ->not->toMatch('/from\s+["`\[]?pages\b/i');
});

it('counts the pages of every offered layout without a query for each one', function (): void {
    test()->actingAsAdmin();
    $used = Layout::factory()->createOne(['site_id' => null]);
    Page::factory()->count(2)->layout($used)->create();
    $search = function (): array {
        $component = LayoutSelect::make('layout_id');
        mountLayoutSelectForSiteTest($component);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $options = $component->getSearchResults('');
        $queries = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/from\s+["`\[]?pages\b/i', $query['query']) === 1)->count();
        DB::disableQueryLog();

        return [$options, $queries];
    };

    [$fewOptions, $fewQueries] = $search();
    $unused = Layout::factory()->count(4)->create(['site_id' => null]);
    [$moreOptions, $moreQueries] = $search();

    expect($moreOptions)->toHaveCount(count($fewOptions) + 4)
        ->and($moreOptions[$used->id])->toContain('Pages: 2')
        ->and($moreOptions[$unused->firstOrFail()->id])->toContain(__('capell-admin::table.layout_usage_unused'))
        ->and($moreQueries)->toBe($fewQueries);
});

/**
 * @return array<string, mixed>
 */
function layoutSelectChildComponents(LayoutSelect $component): array
{
    Schema::make(new CreatePage)
        ->model(Page::class)->components([$component])->getComponents();

    return $component->getChildSchema(LayoutSelect::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [];
}

/** @param array<string, mixed> $state */
function mountLayoutSelectForSiteTest(LayoutSelect $component, array $state = [], ?Page $record = null, string $operation = 'create'): void
{
    Schema::make(FormLivewire::make()->data($state))
        ->model($record ?? Page::class)
        ->operation($operation)
        ->statePath('data')
        ->components([$component])
        ->getComponents();
}

it('offers only selected-site and shared layouts in options and search', function (string $operation): void {
    $siteA = Site::factory()->createOne();
    $siteB = Site::factory()->createOne();
    $siteC = Site::factory()->createOne();
    $layoutA = Layout::factory()->site($siteA)->createOne(['name' => 'Candidate A']);
    $layoutB = Layout::factory()->site($siteB)->createOne(['name' => 'Candidate B']);
    $layoutC = Layout::factory()->site($siteC)->createOne(['name' => 'Candidate C']);
    $shared = Layout::factory()->createOne(['name' => 'Candidate shared', 'site_id' => null]);
    test()->actingAs(ScopedAdminUser::make(collect([$siteA->id, $siteB->id])));
    $component = LayoutSelect::make('layout_id');
    mountLayoutSelectForSiteTest($component, ['site_id' => $siteB->id], operation: $operation);

    expect(validator(['layout_id' => $layoutA->id], ['layout_id' => $component->getValidationRules()])->fails())->toBeTrue();

    foreach ([$component->getSearchResults(''), $component->getSearchResults('Candidate')] as $options) {
        expect($options)->toHaveKeys([$layoutB->id, $shared->id])
            ->not->toHaveKey($layoutA->id)
            ->not->toHaveKey($layoutC->id);
    }
})->with(['create', 'createOption']);

it('uses the edited page site when a configurator omits the site field', function (): void {
    test()->actingAsAdmin();
    $siteA = Site::factory()->createOne();
    $siteB = Site::factory()->createOne();
    $layoutA = Layout::factory()->site($siteA)->createOne();
    $layoutB = Layout::factory()->site($siteB)->createOne();
    $page = Page::factory()->site($siteB)->layout($layoutB)->createOne();
    $component = LayoutSelect::make('layout_id');
    mountLayoutSelectForSiteTest($component, record: $page, operation: 'edit');

    expect($component->getSearchResults(''))->toHaveKey($layoutB->id)->not->toHaveKey($layoutA->id);
    expect(validator(['layout_id' => $layoutB->id], ['layout_id' => $component->getValidationRules()])->passes())->toBeTrue();
});

it('chooses an eligible default and honours configurator restrictions', function (bool $shared): void {
    test()->actingAsAdmin();
    $siteA = Site::factory()->createOne();
    $siteB = Site::factory()->createOne();
    Layout::factory()->site($siteA)->createOne(['default' => true]);
    $layout = Layout::factory()->createOne(['site_id' => $shared ? null : $siteB->id, 'default' => false]);
    $hidden = Layout::factory()->site($siteB)->createOne(['default' => false, 'admin' => ['hidden_from_selection' => true]]);
    $component = LayoutSelect::make('layout_id');
    mountLayoutSelectForSiteTest($component, ['site_id' => $siteB->id]);

    expect($component->getDefaultState())->toBeNull();
    $layout->update(['default' => true]);
    $hidden->update(['default' => true]);

    expect($component->getDefaultState())->toBe($layout->id)
        ->and($component->getSearchResults(''))->not->toHaveKey($hidden->id);

    $component->modifyQueryUsing(function (Builder $query) use ($hidden): void {
        $query->whereKey($hidden->id);
    });
    expect($component->getDefaultState())->toBeNull()
        ->and($component->getSearchResults(''))->toBe([]);
})->with([true, false]);

it('keeps shared layout choices when a configurator supplies no site context', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $siteLayout = Layout::factory()->site($site)->createOne(['default' => true]);
    $shared = Layout::factory()->createOne(['site_id' => null, 'default' => false]);
    $component = LayoutSelect::make('layout_id');
    mountLayoutSelectForSiteTest($component, operation: 'createOption');

    expect($component->getSearchResults(''))->toHaveKey($shared->id)->not->toHaveKey($siteLayout->id);
    expect($component->getDefaultState())->toBeNull();
    $shared->update(['default' => true]);
    expect($component->getDefaultState())->toBe($shared->id);
});

it('says under the select how many pages use the chosen layout, leaving out pages in the bin', function (int $pages, string $text): void {
    test()->actingAsAdmin();
    $layout = Layout::factory()->createOne(['site_id' => null]);
    Page::factory()->count(max($pages - 1, 0))->layout($layout)->create();
    Page::factory()->layout($layout)->createOne()->delete();
    $page = Page::factory()->withTranslations()->layout($layout)->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSeeText($text);
})->with([
    'one page' => [1, 'Used by 1 page'],
    'twelve pages' => [12, 'Used by 12 pages. Changes to the layout show on all of them.'],
]);

it('warns about other pages only when there are any', function (): void {
    test()->actingAsAdmin();
    $layout = Layout::factory()->createOne(['site_id' => null]);
    $page = Page::factory()->withTranslations()->layout($layout)->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSeeText('Changes to the layout show on all of them.');
});

it('counts only the sites a person works on, and says so', function (): void {
    $layout = Layout::factory()->createOne(['site_id' => null]);
    $assignedSite = Site::factory()->createOne();
    Page::factory()->count(2)->site($assignedSite)->layout($layout)->create();
    Page::factory()->count(3)->site(Site::factory()->createOne())->layout($layout)->create();
    test()->actingAs(ScopedAdminUser::make(collect([$assignedSite->getKey()])));

    $component = LayoutSelect::make('layout_id');
    mountLayoutSelectForSiteTest($component, ['site_id' => $assignedSite->getKey(), 'layout_id' => $layout->getKey()]);

    expect($component->usageText())
        ->toBe('Used by 2 pages on your sites. Changes to the layout show on all of them.');
});

it('links to the chosen layout in a new tab, also before the choice is saved', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->layout(Layout::factory()->createOne(['site_id' => null]))->createOne();
    $other = Layout::factory()->createOne(['site_id' => null]);
    $link = TestAction::make('editLayout')->schemaComponent('layout_id', schema: 'form');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHasUrl($link, LayoutResource::getUrl('edit', ['record' => $page->layout_id]))
        ->assertActionShouldOpenUrlInNewTab($link)
        ->set('data.layout_id', $other->getKey())
        ->assertActionHasUrl($link, LayoutResource::getUrl('edit', ['record' => $other]));
});

it('links to a layout the page uses although the list leaves it out', function (): void {
    test()->actingAsAdmin();
    $hidden = Layout::factory()->createOne(['site_id' => null, 'admin' => ['hidden_from_selection' => true]]);
    $page = Page::factory()->withTranslations()->layout($hidden)->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHasUrl(
            TestAction::make('editLayout')->schemaComponent('layout_id', schema: 'form'),
            LayoutResource::getUrl('edit', ['record' => $hidden]),
        )
        ->assertSeeText('Used by 1 page');
});

it('shows the link only to people who may edit the layout', function (bool $mayEdit): void {
    $layout = Layout::factory()->createOne(['site_id' => null]);
    $actor = test()->createUserWithPermission(Permission::findOrCreate('Update:Page', 'web')->name);

    if ($mayEdit) {
        $actor->givePermissionTo(Permission::findOrCreate('Update:Layout', 'web'));
    }

    test()->actingAs($actor);
    $component = LayoutSelect::make('layout_id');
    mountLayoutSelectForSiteTest($component, ['layout_id' => $layout->getKey()]);

    expect($component->chosenLayout()?->is($layout))->toBeTrue()
        ->and($component->getHintActions()[0]->schemaComponent($component)->isVisible())->toBe($mayEdit);
})->with(['may edit' => true, 'may not edit' => false]);

it('offers the same link and count on a new page', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->createOne();
    $layout = Layout::factory()->site($site)->createOne();
    Page::factory()->count(2)->site($site)->layout($layout)->create();

    Livewire::test(CreatePage::class)
        ->set('data.site_id', $site->getKey())
        ->set('data.layout_id', $layout->getKey())
        ->assertSeeText('Used by 2 pages. Changes to the layout show on all of them.')
        ->assertActionHasUrl(
            TestAction::make('editLayout')->schemaComponent('layout_id', schema: 'form'),
            LayoutResource::getUrl('edit', ['record' => $layout]),
        );
});
