<?php

declare(strict_types=1);

use Capell\Admin\Actions\Layouts\BuildLayoutImpactPreviewAction;
use Capell\Admin\Actions\Themes\BuildThemeImpactPreviewAction;
use Capell\Admin\Contracts\EditorImpact\EditorImpactConsequencePlanner;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Themes\Pages\ManageThemes;
use Capell\Admin\Tests\Fixtures\Models\Notice;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Core\Data\EditorImpact\EditorImpactPageData;
use Capell\Core\Data\EditorImpact\EditorImpactPreviewData;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('layout');

afterEach(function (): void {
    Notice::uninstall();
});

it('reports accessible pages, locales, and public urls for a layout', function (): void {
    test()->actingAsAdmin();

    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()
        ->language($english)
        ->withTranslations([$english, $french], siteDomainData: [
            'domain' => 'example.test',
            'scheme' => 'http',
            'path' => null,
        ])
        ->createOne();
    $layout = Layout::factory()->site($site)->createOne();
    $page = Page::factory()->site($site)->layout($layout)->createOne(['name' => 'Shared landing']);

    PageUrl::factory()->page($page)->site($site)->language($english)->createOne(['url' => '/landing']);
    PageUrl::factory()->page($page)->site($site)->language($french)->createOne(['url' => '/landing']);
    PageUrl::factory()->page($page)->site($site)->language($english)->createOne([
        'url' => '/old-landing',
        'type' => UrlTypeEnum::Redirect,
    ]);

    $preview = BuildLayoutImpactPreviewAction::run($layout);

    expect($preview)->toBeInstanceOf(EditorImpactPreviewData::class)
        ->and($preview->pageCount)->toBe(1)
        ->and($preview->siteCount)->toBe(1)
        ->and($preview->localeCount)->toBe(2)
        ->and($preview->pages[0]->name)->toBe('Shared landing')
        ->and($preview->pages[0]->site)->toBe($site->name)
        ->and($preview->pages[0]->locales)->toBe(['en', 'fr'])
        ->and($preview->pages[0]->urls[0]->url)->toBe('http://example.test/landing')
        ->and($preview->pages[0]->urls[1]->url)->toBe('http://example.test/fr/landing');
});

it('counts and names every kind of page on a layout and its theme', function (): void {
    test()->actingAsAdmin();
    Notice::install();
    Blueprint::factory()->theme()->default()->create();
    $site = Site::factory()->withTranslations()->createOne();
    $layout = Layout::factory()->site($site)->createOne(['theme_id' => $site->theme_id]);
    $page = Page::factory()->site($site)->layout($layout)->createOne(['name' => 'About us']);
    $notice = Notice::query()->create([
        'name' => 'Pool closed',
        'site_id' => $site->getKey(),
        'layout_id' => $layout->getKey(),
        'blueprint_id' => $page->blueprint_id,
    ]);
    PageUrl::factory()->site($site)->createOne([
        'pageable_type' => $notice->getMorphClass(),
        'pageable_id' => $notice->getKey(),
        'language_id' => $site->language_id,
        'url' => '/pool-closed',
    ]);

    foreach ([BuildLayoutImpactPreviewAction::run($layout), BuildThemeImpactPreviewAction::run($site->theme)] as $preview) {
        expect($preview?->pageCount)->toBe(2)
            ->and($preview->siteCount)->toBe(1)
            ->and(array_map(static fn (EditorImpactPageData $used): string => $used->type . ': ' . $used->name, $preview->pages))
            ->toBe(['Page: About us', 'Notice: Pool closed'])
            ->and($preview->pages[1]->urls[0]->url)->toEndWith('/pool-closed');
    }

    Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])->assertSuccessful();
    Livewire::test(ManageThemes::class)->mountTableAction('edit', $site->theme)->assertSuccessful();
});

it('limits the preview to assigned sites and fails closed without update access', function (): void {
    $assignedSite = Site::factory()->withTranslations()->createOne();
    $hiddenSite = Site::factory()->withTranslations()->createOne();
    $layout = Layout::factory()->createOne();
    $hiddenLayout = Layout::factory()->site($hiddenSite)->createOne();
    $assignedPage = Page::factory()->site($assignedSite)->layout($layout)->createOne();
    $hiddenPage = Page::factory()->site($hiddenSite)->layout($layout)->createOne();

    PageUrl::factory()->page($assignedPage)->site($assignedSite)->createOne();
    PageUrl::factory()->page($hiddenPage)->site($hiddenSite)->createOne();

    test()->actingAs(ScopedAdminUser::make(collect([$assignedSite->getKey()])));

    $preview = BuildLayoutImpactPreviewAction::run($layout);

    expect($preview)->not->toBeNull()
        ->and($preview->pageCount)->toBe(1)
        ->and($preview->pages[0]->name)->toBe($assignedPage->name);

    expect(BuildLayoutImpactPreviewAction::run($hiddenLayout))->toBeNull();

    auth()->logout();

    expect(BuildLayoutImpactPreviewAction::run($layout))->toBeNull();
});

it('adds no consequence planning when saving beyond the rendered impact preview', function (): void {
    test()->actingAsAdmin();
    $layout = Layout::factory()->createOne();
    $planner = new class implements EditorImpactConsequencePlanner
    {
        public int $calls = 0;

        public function plan(Model $record): array
        {
            $this->calls++;

            return [];
        }
    };
    app()->instance($planner::class, $planner);
    app()->tag($planner::class, EditorImpactConsequencePlanner::TAG);

    $editor = Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()]);
    // The displayed record preview plans consequences during each render.
    $planner->calls = 0;
    $editor->call('$refresh');
    $renderCalls = $planner->calls;

    $editor->fillForm(['name' => 'Saved without consequence planning']);
    $planner->calls = 0;
    $editor->call('save')
        ->assertHasNoFormErrors();

    expect($layout->refresh()->name)->toBe('Saved without consequence planning')
        ->and($planner->calls)->toBe($renderCalls);

    $planner->calls = 0;
    BuildLayoutImpactPreviewAction::run($layout);
    expect($planner->calls)->toBe(0);

    BuildLayoutImpactPreviewAction::run($layout, includeConsequences: true);
    expect($planner->calls)->toBe(1);
});
