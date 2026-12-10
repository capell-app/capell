<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\Page\LayoutSelect;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

require_once dirname(__DIR__, 8) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function pageFormClarityStore(int $sites = 1): Site
{
    $language = Language::factory()->createOne();
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    Layout::factory()->site($site)->createOne();

    for ($i = 1; $i < $sites; $i++) {
        Site::factory()->recycle($language)->withTranslations()->createOne();
    }

    return $site;
}

it('leaves the site field out and still saves the only site when there is one site', function (): void {
    $site = pageFormClarityStore();

    $form = Livewire::test(CreatePage::class)->assertSuccessful();

    expect($form->html())->not->toContain('for="form.site_id"');

    $form->fillForm(['name' => 'Only site page'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Page::query()->where('name', 'Only site page')->value('site_id'))->toBe($site->id);
});

it('saves the only site even when it is not the default site', function (): void {
    $site = pageFormClarityStore();
    $site->forceFill(['default' => false])->save();

    $form = Livewire::test(CreatePage::class)->assertSuccessful();

    expect($form->html())->not->toContain('for="form.site_id"');

    $form->fillForm(['name' => 'Non-default only site page'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Page::query()->where('name', 'Non-default only site page')->value('site_id'))->toBe($site->id);
});

it('keeps the site field when people can choose between sites', function (): void {
    pageFormClarityStore(sites: 2);

    expect(Livewire::test(CreatePage::class)->html())->toContain('for="form.site_id"');
});

it('does not announce "Select an option" on required selects that already have a value', function (): void {
    pageFormClarityStore(sites: 2);

    $html = Livewire::test(CreatePage::class)->html();

    expect($html)->toContain('for="form.layout_id"')
        ->and($html)->not->toContain('Select an option.');
});

it('still announces "Select an option" on a required select with no value', function (): void {
    pageFormClarityStore(sites: 2);

    $form = Livewire::test(CreatePage::class)->fillForm(['layout_id' => null]);

    expect($form->html())->toContain('Select an option.');
});

it('explains publishing once, using the same name as the field label', function (): void {
    pageFormClarityStore();

    $text = strip_tags(Livewire::test(CreatePage::class)->html());

    expect(substr_count($text, 'Save as draft to keep this page unpublished'))->toBe(1)
        ->and($text)->not->toContain('Visible from')
        ->and($text)->not->toContain('use Schedule');
});

it('shows each layout option with its page count once', function (): void {
    $site = pageFormClarityStore();
    $layout = Layout::query()->firstOrFail();
    Page::factory()->site($site)->count(3)->create(['layout_id' => $layout->id]);

    $form = Livewire::test(CreatePage::class);
    $instance = $form->instance();
    assert($instance instanceof CreatePage);
    $schema = expectPresent($instance->getSchema(expectPresent($instance->getDefaultTestingSchemaName())));
    $select = expectPresent($schema->getComponent('layout_id'));
    assert($select instanceof LayoutSelect);

    $options = collect($select->getSearchResults(''))->implode(' ');
    $text = preg_replace('/\s+/', ' ', strip_tags($options));

    expect($text)->not->toMatch('/\(\d+\)/')
        ->and($text)->toMatch('/Pages:? 3/');
});

it('says a draft page is a draft once, and keeps one schedule action', function (): void {
    $site = pageFormClarityStore();
    $page = Page::factory()->site($site)->createOne(['visible_from' => PagePublishSentinel::draftValue()]);

    $text = trim((string) preg_replace('/\s+/', ' ', strip_tags(
        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html(),
    )));

    expect(substr_count($text, 'Draft'))->toBe(1)
        ->and($text)->not->toContain('Not published yet')
        ->and($text)->toContain('Not live yet. Visitors cannot see this page.')
        ->and($text)->toContain('Set date')
        ->and(substr_count($text, 'Publish on'))->toBe(0)
        ->and(substr_count($text, 'Publishes on'))->toBe(1);
});

it('says a page has an active URL instead of leaving the availability column blank', function (): void {
    $site = pageFormClarityStore();
    $page = Page::factory()->site($site)->withTranslations()->createOne();
    PageUrl::factory()->site($site)->page($page)->language($site->language)->createOne(['url' => '/healthy', 'status' => true]);

    Livewire::test(ListPages::class)
        ->set('activeTab', 'all')
        ->assertTableColumnStateSet('availability', 'Has active URL', $page);
});

it('does not repeat the page type under the page title', function (): void {
    $site = pageFormClarityStore();
    $blueprint = Blueprint::factory()->page()->createOne(['name' => 'Distinctive Landing Type']);
    $page = Page::factory()->site($site)->withTranslations()->createOne(['blueprint_id' => $blueprint->id]);

    $component = Livewire::test(ListPages::class)->set('activeTab', 'all');
    $summary = domElement(domXPath($component->html()), '//div[contains(@class,"capell-page-summary")]');

    expect(domText($summary))->not->toContain('Distinctive Landing Type');

    // It still has its own column, which an editor can switch on.
    $component->assertTableColumnStateSet('blueprint.name', 'Distinctive Landing Type', $page);
});
