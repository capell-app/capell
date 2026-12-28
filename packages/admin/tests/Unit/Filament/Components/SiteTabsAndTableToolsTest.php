<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\DefaultToggle;
use Capell\Admin\Filament\Components\Forms\Editor\TinyEditor;
use Capell\Admin\Filament\Components\Forms\Site\SettingsSchema;
use Capell\Admin\Filament\Components\Forms\Site\Tab\MediaTab;
use Capell\Admin\Filament\Components\Tables\Actions\VisitUrlAction;
use Capell\Admin\Filament\Components\Tables\Filters\PageSelectFilter;
use Capell\Admin\Tests\Fixtures\Livewire;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

require_once dirname(__DIR__, 6) . '/tests/Support/DomQuery.php';

it('builds the site media tab schema', function (): void {
    $tab = MediaTab::make();

    expect($tab->getLabel())->toBe(__('capell-admin::tab.media'));
});

it('names the page select filter, so saved filter links keep working', function (): void {
    expect(PageSelectFilter::make()->getName())->toBe('page_filter');
});

it('filters pageable table records and describes the selected pages', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    $type = Blueprint::factory()->page()->createOne(['key' => 'standard']);
    $alphaPage = Page::factory()->site($site)->type($type)->createOne(['name' => 'Alpha page']);
    $betaPage = Page::factory()->site($site)->type($type)->createOne(['name' => 'Beta page']);
    $otherPage = Page::factory()->site($site)->type($type)->createOne(['name' => 'Other page']);

    $alphaUrl = PageUrl::factory()->site($site)->page($alphaPage)->createOne(['url' => '/alpha']);
    $betaUrl = PageUrl::factory()->site($site)->page($betaPage)->createOne(['url' => '/beta']);
    PageUrl::factory()->site($site)->page($otherPage)->createOne(['url' => '/other']);

    $filter = PageSelectFilter::make()->multiple();
    $state = [
        'pageable_type' => $alphaPage->getMorphClass(),
        'pageable_id' => [$alphaPage->getKey(), $betaPage->getKey()],
    ];

    $filteredIds = $filter
        ->apply(PageUrl::query(), $state)
        ->pluck('id')
        ->all();

    expect($filteredIds)->toBe([$alphaUrl->getKey(), $betaUrl->getKey()])
        ->and(pageSelectFilterIndicatorForTest($filter, $state))->toBe(
            __('capell-admin::filter.page', ['search' => 'Alpha page, Beta page']),
        )
        ->and(pageSelectFilterIndicatorForTest($filter, []))->toBeNull()
        ->and($filter->apply(PageUrl::query(), [])->count())->toBe(3)
        ->and($filter->apply(PageUrl::query(), [
            'pageable_type' => '',
            'pageable_id' => '',
        ])->count())->toBe(3);
});

it('configures visit url action defaults', function (): void {
    $action = VisitUrlAction::make();

    expect(VisitUrlAction::getDefaultName())->toBe('visit-page')
        ->and($action->getLabel())->toBe(__('capell-admin::button.visit_page'));
});

it('configures tiny editor defaults for admin content fields', function (): void {
    expect(TinyEditor::make('body')->getMinHeight())->toBe(300);
});

/**
 * @param  array<string, mixed>  $state
 */
function pageSelectFilterIndicatorForTest(PageSelectFilter $filter, array $state): ?string
{
    $livewire = Mockery::mock(HasTable::class);
    $livewire->shouldReceive('getTableFilterState')->with($filter->getName())->andReturn($state);
    $indicator = $filter->table(Table::make($livewire))->getIndicators()[0] ?? null;

    $label = $indicator?->getLabel();

    return $label instanceof Htmlable ? $label->toHtml() : $label;
}

it('describes the default site toggle in the site settings schema', function (): void {
    $schema = Schema::make(Livewire::make())->model(Site::class)->operation('edit');
    $schema->components(SettingsSchema::make($schema));

    $toggle = array_find($schema->getComponents(withHidden: true), static fn (mixed $component): bool => $component instanceof DefaultToggle);

    expect($toggle)->toBeInstanceOf(DefaultToggle::class);
    assert($toggle instanceof DefaultToggle);
    $dom = domXPath($toggle->toHtml());

    expect($toggle->getLabel())->toBe(__('capell-admin::form.default_site'))
        ->and(domCount($dom, '//button[@role="switch" and @id="default"]'))->toBe(1)
        ->and(trim(domText(domElement($dom, '//span[@class="fi-sc-text"]'))))->toBe(__('capell-admin::form.default_site_helper'));
});
