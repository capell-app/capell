<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\NewPageFormExtender;
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Data\Pages\PageTableStatusData;
use Capell\Admin\Enums\CacheEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions\Table\ReplicatePageAction;
use Capell\Admin\Filament\Components\Tables\Actions\VisitUrlAction;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertSoftDeleted;

use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('supports common page table controls', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()
        ->recycle($language)
        ->withTranslations()
        ->create();
    // The language filter only shows once a site has a second language.
    Translation::factory()->translatable($site)->language(Language::factory()->createOne())->createOne();
    Page::factory()->createOne(['name' => 'Outside site page']);

    $defaultType = Blueprint::factory()->page()->default()->create();
    $alternateType = Blueprint::factory()->page()->create();

    $pages = Page::factory()
        ->count(5)
        ->recycle($language)
        ->recycle($site)
        ->withTranslations()
        ->sequence(fn (Sequence $sequence): array => [
            'name' => sprintf('Language(%d)', $sequence->index),
            'blueprint_id' => $sequence->index === 0 ? $alternateType->getKey() : $defaultType->getKey(),
        ])
        ->create();

    $alternateTypePage = $pages->firstWhere('blueprint_id', $alternateType->getKey());
    $searchPage = $pages->get(2);
    $sortedPages = Page::query()
        ->whereIn('id', $pages->pluck('id'))
        ->orderBy('name')
        ->get();

    expect($alternateTypePage)->toBeInstanceOf(Page::class)
        ->and($searchPage)->toBeInstanceOf(Page::class);
    assert($alternateTypePage instanceof Page);
    assert($searchPage instanceof Page);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->toggleAllTableColumns()
        ->filterTable('site_id', $site->getKey())
        ->assertTableFilterExists('filter')
        ->set('tableFilters.filter.language_id', $language->getKey())
        ->assertCountTableRecords(5)
        ->assertCanSeeTableRecords($pages)
        ->sortTable('name')
        ->assertCanSeeTableRecords($sortedPages, inOrder: true)
        ->searchTable($searchPage->name)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$searchPage])
        ->assertCanNotSeeTableRecords($pages->where('id', '!=', $searchPage->getKey()))
        ->searchTable()
        ->filterTable('blueprint_id', $alternateType->getKey())
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$alternateTypePage])
        ->resetTableFilters()
        ->set('activeTab', $site->getKey())
        ->assertCountTableRecords(5);
    // TODO fix this when accessing morph json relations
    // ->assertTableColumnStateSet('translation.title', state: $page->translation->title, record: $page)
});

it('shows normal pages by default and keeps system pages behind the advanced filter', function (): void {
    $defaultType = Blueprint::factory()
        ->page()
        ->createOne(['group' => null, 'name' => 'Default page']);
    $marketingType = Blueprint::factory()
        ->page()
        ->createOne(['group' => 'marketing', 'name' => 'Marketing page']);
    $systemType = Blueprint::factory()
        ->page()
        ->createOne(['group' => BlueprintGroupEnum::System->value, 'name' => 'System page']);

    $defaultPage = Page::factory()
        ->type($defaultType)
        ->createOne(['name' => 'Default visible page']);
    $marketingPage = Page::factory()
        ->site($defaultPage->site)
        ->type($marketingType)
        ->createOne(['name' => 'Marketing visible page']);
    $systemPage = Page::factory()
        ->site($defaultPage->site)
        ->type($systemType)
        ->createOne(['name' => 'Protected system page']);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(2)
        ->assertCanSeeTableRecords([$defaultPage, $marketingPage])
        ->assertCanNotSeeTableRecords([$systemPage]);
});

it('creates a draft page from only a title and page type and opens the editor', function (): void {
    $defaultType = Blueprint::factory()->page()->default()->createOne(['name' => 'Default']);
    Blueprint::factory()->page()->createOne(['name' => 'Article']);
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();

    $component = Livewire::test(ListPages::class)
        ->assertActionVisible('create')
        ->mountAction('create')
        ->assertSchemaStateSet(['blueprint_id' => $defaultType->id, 'site_id' => $site->id]);

    $fields = collect($component->instance()->getSchema('mountedActionSchema0')?->getFlatFields() ?? [])
        ->filter(static fn (Field $field): bool => $field->isVisible())
        ->keys()
        ->values()
        ->all();

    expect($fields)->toBe(['name', 'blueprint_id']);

    $component->fillForm(['name' => 'About our team'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.page_created', ['title' => 'About our team']));

    $page = Page::query()->where('name', 'About our team')->sole();
    $translation = $page->translations()->sole();

    $component->assertRedirect(GetEditPageResourceUrlAction::run($page));

    expect($page->blueprint_id)->toBe($defaultType->id)
        ->and($page->site_id)->toBe($site->id)
        ->and($page->layout_id)->not->toBeNull()
        ->and($translation->title)->toBe('About our team')
        ->and($translation->meta['slug'] ?? null)->toBe('about-our-team')
        ->and(PagePublishSentinel::isDraftValue($page->visible_from))->toBeTrue();
});

it('asks only for a title when there is one page type', function (): void {
    Blueprint::factory()->page()->default()->createOne(['name' => 'Default']);
    Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldVisible('name')
        ->assertFormFieldHidden('blueprint_id')
        ->assertFormFieldDoesNotExist('parent_id');
});

it('creates editorial page types but refuses fixed system types', function (): void {
    Blueprint::factory()->page()->default()->createOne(['name' => 'Default']);
    $landingType = Blueprint::factory()->page()->createOne(['name' => 'Landing page']);
    $notFoundType = Blueprint::factory()->page()->createOne(['name' => 'Page not found', 'group' => BlueprintGroupEnum::System->value]);
    $disabledType = Blueprint::factory()->page()->createOne(['name' => 'Disabled page', 'status' => false]);
    Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();

    foreach ([$notFoundType, $disabledType] as $refusedType) {
        Livewire::test(ListPages::class)
            ->callAction('create', ['name' => 'Refused ' . $refusedType->name, 'blueprint_id' => $refusedType->id])
            ->assertHasFormErrors(['blueprint_id']);
    }

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'Spring campaign', 'blueprint_id' => $landingType->id])
        ->assertHasNoFormErrors();

    expect(Page::query()->pluck('blueprint_id', 'name')->all())->toBe(['Spring campaign' => $landingType->id]);
});

it('explains why a page cannot be created when the site has no layout', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    Site::factory()->withTranslations()->createOne(['default' => true]);

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'No layout yet'])
        ->assertNotified(__('capell-admin::message.quick_create_page_failed'));

    expect(Page::query()->where('name', 'No layout yet')->exists())->toBeFalse();
});

it('does not create a second page at an address that is already taken', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->withTranslations()->hasSiteDomains()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'About'])
        ->assertHasNoFormErrors();

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'About'])
        ->assertNotified(__('capell-admin::message.quick_create_page_failed'));

    expect(Page::query()->where('site_id', $site->id)->where('name', 'About')->count())->toBe(1);
});

it('starts a new page in the main language of its site, whichever language the site got first', function (): void {
    $english = Language::factory()->english()->createOne(['default' => true]);
    $french = Language::factory()->french()->createOne(['default' => false]);
    Blueprint::factory()->page()->default()->createOne();
    Site::factory()->language($french)->withTranslations([$english, $french])->createOne(['default' => true]);
    Layout::factory()->default()->createOne();

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'About'])
        ->assertHasNoFormErrors();

    expect(Page::query()->where('name', 'About')->sole()->translations->pluck('language_id')->all())->toBe([$french->id]);
});

it('adds a sub-page from the row of its parent, on the parent’s site and in one of its languages', function (): void {
    $english = Language::factory()->english()->createOne(['default' => true]);
    $french = Language::factory()->french()->createOne(['default' => false]);
    Site::factory()->language($french)->withTranslations($french)->createOne(['default' => true]);
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne(['default' => false]);
    Layout::factory()->createOne(['default' => true, 'site_id' => null]);
    $type = Blueprint::factory()->page()->default()->createOne();
    $home = Blueprint::factory()->page()->createOne(['admin' => ['without_parent_page' => true]]);
    $parent = Page::factory()->site($site)->type($type)->withTranslations($english)->createOne(['name' => 'Services']);
    $binned = Page::factory()->site($site)->type($type)->withTranslations($english)->createOne();
    $binned->delete();

    $list = Livewire::test(ListPages::class)
        ->assertTableActionVisible('addSubPage', $parent)
        // Drawn in the row, too: a row draws a copy of the action, which the line above does not see.
        ->assertSeeText('Add sub-page')
        ->mountTableAction('addSubPage', $parent)
        ->assertMountedActionModalSee(__('capell-admin::heading.add_sub_page', ['page' => 'Services']))
        ->assertSchemaStateSet(['site_id' => $site->id, 'language_id' => $english->id, 'blueprint_id' => $type->id]);
    $fields = $list->instance()->getSchema('mountedActionSchema0')?->getFlatFields(withHidden: true) ?? [];
    expect($fields['blueprint_id']->getOptions())->not->toHaveKey($home->id)
        ->and($fields['language_id']->getOptions())->toBe([$english->id => $english->name])
        ->and($fields['site_id']->isVisible())->toBeFalse();

    $list->fillForm(['name' => 'Repairs'])->callMountedTableAction()->assertHasNoFormErrors();
    $page = Page::query()->where('name', 'Repairs')->sole();
    $list->assertRedirect(GetEditPageResourceUrlAction::run($page));

    expect($page->parent_id)->toBe($parent->id)->and($page->site_id)->toBe($site->id);

    Livewire::test(ListPages::class)->filterTable('trashed', true)->assertTableActionHidden('addSubPage', $binned);
});

it('lets an installed package add a New page choice and act on the created page', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();

    app()->bind('test.new-page-extender', fn (): NewPageFormExtender => new class implements NewPageFormExtender
    {
        public function fields(): array
        {
            return [TextInput::make('test_extension_note')->label('Extension note')];
        }

        public function created(Page $page, array $data): void
        {
            $page->forceFill(['name' => $page->name . ' / ' . $data['test_extension_note']])->saveQuietly();
        }
    });
    app()->tag(['test.new-page-extender'], NewPageFormExtender::TAG);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldVisible('test_extension_note')
        ->fillForm(['name' => 'Contact us', 'test_extension_note' => 'from extension'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(Page::query()->pluck('name')->all())->toBe(['Contact us / from extension']);
});

it('creates no page when a New page extension fails', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();

    app()->bind('test.failing-new-page-extender', fn (): NewPageFormExtender => new class implements NewPageFormExtender
    {
        public function fields(): array
        {
            return [];
        }

        public function created(Page $page, array $data): void
        {
            throw ValidationException::withMessages(['test' => 'That menu no longer exists.']);
        }
    });
    app()->tag(['test.failing-new-page-extender'], NewPageFormExtender::TAG);

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'Rolled back'])
        ->assertNotified(__('capell-admin::message.quick_create_page_failed'));

    expect(Page::query()->where('name', 'Rolled back')->exists())->toBeFalse();
});

it('requires a name before creating a page', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    Site::factory()->withTranslations()->createOne(['default' => true]);

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => ''])
        ->assertHasFormErrors(['name' => 'required']);

    expect(Page::query()->count())->toBe(0);
});

it('only shows site and language choices when there is more than one', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    Site::factory()->withTranslations()->createOne(['default' => true]);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldHidden('site_id')
        ->assertFormFieldHidden('language_id');

    Site::factory()->withTranslations()->createOne(['default' => false]);

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldVisible('site_id');
});

it('can show all pages or only system pages through the system pages filter', function (): void {
    $defaultType = Blueprint::factory()
        ->page()
        ->createOne(['group' => null, 'name' => 'Default page']);
    $marketingType = Blueprint::factory()
        ->page()
        ->createOne(['group' => 'marketing', 'name' => 'Marketing page']);
    $systemType = Blueprint::factory()
        ->page()
        ->createOne(['group' => BlueprintGroupEnum::System->value, 'name' => 'System page']);

    $defaultPage = Page::factory()
        ->type($defaultType)
        ->createOne(['name' => 'Default filtered page']);
    $marketingPage = Page::factory()
        ->site($defaultPage->site)
        ->type($marketingType)
        ->createOne(['name' => 'Marketing filtered page']);
    $systemPage = Page::factory()
        ->site($defaultPage->site)
        ->type($systemType)
        ->createOne(['name' => 'System filtered page']);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(2)
        ->set('tableFilters.system_pages.value', true)
        ->assertCountTableRecords(3)
        ->assertCanSeeTableRecords([$defaultPage, $marketingPage, $systemPage])
        ->set('tableFilters.system_pages.value', false)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$systemPage])
        ->assertCanNotSeeTableRecords([$defaultPage, $marketingPage]);
});

it('site tab badges follow the system pages filter', function (): void {
    Cache::flush();

    $defaultType = Blueprint::factory()
        ->page()
        ->createOne(['group' => null]);
    $systemType = Blueprint::factory()
        ->page()
        ->createOne(['group' => BlueprintGroupEnum::System->value]);
    $primarySite = Site::factory()->createOne();
    $secondarySite = Site::factory()->createOne();

    Page::factory()
        ->site($primarySite)
        ->type($defaultType)
        ->createOne();
    Page::factory()
        ->site($primarySite)
        ->type($systemType)
        ->createOne();
    Page::factory()
        ->site($secondarySite)
        ->type($defaultType)
        ->createOne();

    $normalTabs = Livewire::test(ListPages::class)
        ->instance()
        ->getTabs();

    $allTabs = Livewire::test(ListPages::class)
        ->set('tableFilters.system_pages.value', true)
        ->instance()
        ->getTabs();

    $systemTabs = Livewire::test(ListPages::class)
        ->set('tableFilters.system_pages.value', false)
        ->instance()
        ->getTabs();

    expect($normalTabs[$primarySite->getKey()]->getBadge())->toBe('1')
        ->and($allTabs[$primarySite->getKey()]->getBadge())->toBe('2')
        ->and($systemTabs[$primarySite->getKey()]->getBadge())->toBe('1')
        ->and(Cache::has(CacheEnum::siteTabs(Site::class, 'pages')))->toBeFalse();
});

it('renders page summary and publish status in the pages table', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-23 09:00:00'));

    $parent = Page::factory()->createOne(['name' => 'Parent page']);
    $page = Page::factory()
        ->parent($parent)
        ->create([
            'name' => 'Scheduled page',
            'updated_at' => CarbonImmutable::parse('2026-05-22 09:00:00'),
            'visible_from' => CarbonImmutable::parse('2026-05-27 10:00:00'),
        ]);
    $page->layout()->update(['name' => 'Start your site Layout']);
    $page->pageUrls()->delete();

    PageUrl::factory()
        ->page($page)
        ->site($page->site)
        ->language($page->site->language)
        ->create(['url' => '/company/scheduled-page']);

    Page::factory()
        ->parent($page)
        ->create(['name' => 'Child page']);

    $component = Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertSee('Scheduled page')
        ->assertSee('Parent page')
        ->assertSee('/company/scheduled-page')
        ->assertSee('1 child')
        ->assertDontSee('Start your site Layout')
        ->assertSee('4d')
        ->assertSee('1 day ago')
        ->assertDontSeeHtml('data-page-summary-thumbnail')
        ->assertDontSee(__('capell-admin::table.page_health_missing_image'))
        ->assertDontSee(__('capell-admin::table.image'))
        ->assertTableActionVisible(VisitUrlAction::getDefaultName(), record: $page);

    $table = $component->instance();

    // Title and path, status and date are the whole row until a column is switched on.
    expect($table->isTableColumnToggledHidden('name'))->toBeFalse()
        ->and($table->isTableColumnToggledHidden('publish_status'))->toBeFalse()
        ->and($table->isTableColumnToggledHidden('updated_at'))->toBeFalse()
        ->and($table->isTableColumnToggledHidden('availability'))->toBeTrue()
        ->and($table->isTableColumnToggledHidden('blueprint.name'))->toBeTrue()
        // One language per site: the languages column is not offered at all.
        ->and($table->getTable()->getColumn('translations.language')?->isHidden())->toBeTrue()
        ->and($table->getTable()->getColumn('availability')?->isToggleable())->toBeTrue()
        ->and($table->getTable()->getColumn('blueprint.name')?->isToggleable())->toBeTrue();
});

it('links the page summary to its edit page without nesting links inside the row link', function (): void {
    $site = Site::factory()
        ->withTranslations(siteDomainData: [
            'scheme' => 'https',
            'domain' => 'example.test',
            'path' => null,
        ])
        ->createOne();
    $parent = Page::factory()->site($site)->withTranslations()->createOne(['name' => 'Summary parent']);
    $page = Page::factory()->site($site)->parent($parent)->withTranslations()->createOne(['name' => 'Summary child']);
    $page->pageUrls()->whereNull('type')->update(['url' => '/summary-child']);

    $html = Livewire::test(ListPages::class)
        ->toggleAllTableColumns()
        ->assertSuccessful()
        ->html();

    // The server must never send an anchor inside another anchor: a browser closes the
    // outer one and re-parents the rest, which is what hid the visible summary from its
    // edit link. Parsed documents cannot show this, so read the markup as sent.
    preg_match_all('/<(\/?)a[\s>]/i', (string) $html, $tags);
    $depth = 0;
    $deepest = 0;

    foreach ($tags[1] as $closing) {
        $depth = max(0, $depth + ($closing === '/' ? -1 : 1));
        $deepest = max($deepest, $depth);
    }

    expect(substr_count((string) $html, 'capell-page-summary'))->toBeGreaterThan(0)
        ->and($deepest)->toBe(1);

    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    $editLink = collect($document->querySelectorAll('[data-page-summary-edit-link]'))
        ->first(fn (Element $link): bool => trim($link->textContent ?? '') === 'Summary child');

    expect($editLink)->toBeInstanceOf(Element::class)
        ->and($editLink?->getAttribute('href'))->toStartWith(GetEditPageResourceUrlAction::run($page));

    $publicLink = $document->querySelector('.capell-page-summary a[href="https://example.test/summary-child"]');

    expect($publicLink)->toBeInstanceOf(Element::class)
        ->and($publicLink?->getAttribute('rel'))->toBe('noopener noreferrer');

    $parentLink = collect($document->querySelectorAll('a'))
        ->first(fn (Element $link): bool => trim($link->textContent ?? '') === 'Summary parent'
            && ! $link->closest('.capell-page-summary') instanceof Element);

    expect($parentLink)->toBeInstanceOf(Element::class)
        ->and($parentLink?->getAttribute('href'))->toBe(GetEditPageResourceUrlAction::run($parent));
});

it('groups related page record actions', function (): void {
    $page = Page::factory()->createOne();
    $pageName = $page->name;
    $blueprintName = 'Updated page type';

    $component = Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertTableActionHasUrl('edit-layout', LayoutResource::getUrl('edit', ['record' => $page->layout]), record: $page)
        ->mountTableAction('edit-blueprint', $page)
        ->assertMountedActionModalSee('Edit Page Blueprint')
        ->assertSchemaStateSet([
            'name' => $page->blueprint->name,
            'type' => BlueprintSubjectEnum::Page->value,
        ])
        ->setTableActionData(['name' => $blueprintName])
        ->callMountedTableAction()
        ->assertHasNoFormErrors();

    $recordActions = $component->instance()->getTable()->getRecordActions();

    expect($recordActions[0]->getName())->toBe('restore')
        ->and($recordActions[1]->getName())->toBe('edit')
        ->and($recordActions[2]->getName())->toBe('visual-editor')
        ->and($recordActions[3])->toBeInstanceOf(ActionGroup::class);

    assert($recordActions[3] instanceof ActionGroup);

    expect(array_keys($recordActions[3]->getFlatActions()))
        ->toContain(VisitUrlAction::getDefaultName(), 'edit-layout', 'edit-blueprint')
        ->and(array_keys($recordActions[3]->getFlatActions()))->not->toContain('edit');

    expect($page->refresh()->name)->toBe($pageName)
        ->and($page->blueprint->refresh()->name)->toBe($blueprintName);
});

it('hides blueprint editing from page listers without blueprint update permission', function (): void {
    $page = Page::factory()->createOne();
    Permission::findOrCreate('ViewAny:Page');

    $user = test()->createUserWithPermission('ViewAny:Page');
    $user->assignedSiteIds = collect([$page->site_id]);

    test()->actingAs($user);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$page])
        ->assertTableActionHidden('edit-layout', record: $page)
        ->assertTableActionHidden('edit-blueprint', record: $page);
});

it('shows blueprint editing to page listers with blueprint update permission', function (): void {
    $page = Page::factory()->createOne();
    Permission::findOrCreate('ViewAny:Page');
    Permission::findOrCreate(ResourceEnum::Blueprint->permission('update'));

    $user = test()->createUserWithPermission([
        'ViewAny:Page',
        ResourceEnum::Blueprint->permission('update'),
    ]);
    $user->assignedSiteIds = collect([$page->site_id]);

    test()->actingAs($user);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$page])
        ->assertTableActionVisible('edit-blueprint', record: $page);
});

it('loads optional page table relations only when their columns are visible', function (): void {
    $parent = Page::factory()->createOne(['name' => 'Optional relation parent']);
    $page = Page::factory()
        ->parent($parent)
        ->withTranslations()
        ->createOne(['name' => 'Optional relation page']);

    $defaultComponent = Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->searchTable($page->name)
        ->instance();

    $defaultRecord = $defaultComponent->getFilteredTableQuery()->first();
    assert($defaultRecord instanceof Page);

    // Without a language filter every translation is loaded, so titles resolve in each
    // page's site default language; one unconstrained `translation` row would not.
    expect($defaultRecord->relationLoaded('parent'))->toBeFalse()
        ->and($defaultRecord->relationLoaded('translations'))->toBeTrue()
        ->and($defaultRecord->relationLoaded('creator'))->toBeFalse()
        ->and($defaultRecord->relationLoaded('editor'))->toBeFalse()
        ->and($defaultRecord->relationLoaded('layout'))->toBeTrue()
        ->and($defaultRecord->relationLoaded('blueprint'))->toBeTrue()
        ->and($defaultRecord->relationLoaded('translation'))->toBeFalse()
        ->and($defaultRecord->relationLoaded('pageUrls'))->toBeTrue();

    $expandedComponent = Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->toggleAllTableColumns()
        ->searchTable($page->name)
        ->instance();

    $expandedRecord = $expandedComponent->getFilteredTableQuery()->first();
    assert($expandedRecord instanceof Page);

    expect($expandedRecord->relationLoaded('parent'))->toBeTrue()
        ->and($expandedRecord->relationLoaded('translations'))->toBeTrue()
        ->and($expandedRecord->relationLoaded('creator'))->toBeTrue()
        ->and($expandedRecord->relationLoaded('editor'))->toBeTrue();
});

it('resolves visit action url for the filtered page language', function (): void {
    $english = Language::factory()->english()->create();
    $french = Language::factory()->french()->create();

    $site = Site::factory()
        ->language($english)
        ->withTranslations([$english, $french], siteDomainData: [
            'scheme' => 'https',
            'domain' => 'example.test',
            'path' => null,
        ])
        ->create();

    $page = Page::factory()
        ->site($site)
        ->withTranslations([$english, $french])
        ->create(['name' => 'Translated page']);

    $frenchUrl = PageUrl::query()
        ->where('pageable_id', $page->getKey())
        ->where('pageable_type', $page->getMorphClass())
        ->where('language_id', $french->getKey())
        ->sole();

    $frenchUrl->update(['url' => '/fr/translated-page']);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->set('tableFilters.filter.language_id', $french->getKey())
        ->assertSee('/fr/translated-page')
        ->assertTableActionVisible(VisitUrlAction::getDefaultName(), record: $page);
});

it('hides visit action when the page url has no active site domain', function (): void {
    $language = Language::factory()->english()->create();
    $site = Site::factory()
        ->language($language)
        ->withTranslations($language)
        ->create();

    SiteDomain::query()
        ->where('site_id', $site->getKey())
        ->where('language_id', $language->getKey())
        ->delete();

    $page = Page::factory()
        ->site($site)
        ->withTranslations($language)
        ->create(['name' => 'Page with deleted domain']);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertSee('/page-with-deleted-domain-en')
        ->assertTableActionHidden(VisitUrlAction::getDefaultName(), record: $page);
});

it('renders compact page health indicators in the page summary', function (): void {
    $page = Page::factory()->createOne(['name' => 'Needs work page']);

    $page->pageUrls()->delete();
    $page->translations()->delete();

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertSee('Needs work page')
        ->assertSee(__('capell-admin::table.page_address_none'))
        ->assertSee(__('capell-admin::table.page_health_missing_title'))
        ->assertDontSee(__('capell-admin::table.page_health_missing_image'))
        ->assertTableActionHidden(VisitUrlAction::getDefaultName(), record: $page);
});

it('filters pages by direct URL availability without inventing a page status', function (): void {
    $noActiveUrlPage = Page::factory()->createOne(['name' => 'No active URL page']);
    $noActiveUrlPage->pageUrls()->update(['status' => false]);

    $partiallyDisabledPage = Page::factory()->site($noActiveUrlPage->site)->createOne(['name' => 'Partially disabled URL page']);
    PageUrl::factory()
        ->page($partiallyDisabledPage)
        ->site($partiallyDisabledPage->site)
        ->language($partiallyDisabledPage->site->language)
        ->createOne(['status' => false]);
    PageUrl::factory()
        ->page($partiallyDisabledPage)
        ->site($partiallyDisabledPage->site)
        ->language($partiallyDisabledPage->site->language)
        ->createOne(['status' => true]);

    $activePage = Page::factory()->site($noActiveUrlPage->site)->createOne(['name' => 'Active URL page']);
    PageUrl::factory()
        ->page($activePage)
        ->site($activePage->site)
        ->language($activePage->site->language)
        ->createOne(['status' => true]);

    $component = Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->filterTable('availability', 'no_active_url')
        ->assertCanSeeTableRecords([$noActiveUrlPage])
        ->assertCanNotSeeTableRecords([$partiallyDisabledPage, $activePage]);

    $component
        ->resetTableFilters()
        ->filterTable('availability', 'some_urls_disabled')
        ->assertCanSeeTableRecords([$partiallyDisabledPage])
        ->assertCanNotSeeTableRecords([$noActiveUrlPage, $activePage]);
});

it('page table status can be supplied by a package resolver', function (): void {
    $visiblePage = Page::factory()->createOne(['name' => 'Visible workflow page']);
    Page::factory()->createOne(['name' => 'Hidden workflow page']);

    app()->bind(PageTableStatusResolver::class, fn (): PageTableStatusResolver => new readonly class($visiblePage->getKey()) implements PageTableStatusResolver
    {
        public function __construct(private int $visiblePageId) {}

        /**
         * @template TModel of Model&Pageable<covariant Model>&Publishable
         *
         * @param  Builder<TModel>  $query
         * @return Builder<TModel>
         */
        public function modifyQuery(Builder $query): Builder
        {
            return $query->whereKey($this->visiblePageId);
        }

        public function resolve(Model&Pageable&Publishable $page): PageTableStatusData
        {
            return new PageTableStatusData(
                label: 'Awaiting review',
                shortLabel: 'Review',
                tooltip: 'Workflow package supplied this status.',
                color: 'info',
                icon: Heroicon::OutlinedClipboardDocumentCheck,
            );
        }
    });

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->assertSee('Visible workflow page')
        ->assertDontSee('Hidden workflow page')
        ->assertSee('Review')
        ->assertSee('Workflow package supplied this status.');
});

it('escapes page urls before rendering links', function (): void {
    $page = Page::factory()->createOne();

    PageUrl::factory()
        ->page($page)
        ->site($page->site)
        ->language($page->site->language)
        ->create(['url' => "/safe'><script>alert(1)</script>"]);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->toggleAllTableColumns()
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;');
});

it('escapes page names before rendering table links', function (): void {
    Page::factory()->createOne(['name' => 'Page <script>alert(1)</script>']);

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertSeeHtml('Page &lt;script&gt;alert(1)&lt;/script&gt;');
});

it('can delete page', function (): void {
    $page = Page::factory()->createOne();

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->callAction(TestAction::make(DeleteAction::class)->table($page))
        ->assertHasNoFormErrors();

    assertSoftDeleted($page, ['id' => $page->id]);
});

it('can group delete pages', function (): void {
    $pages = Page::factory()->count(5)->create();

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->selectTableRecords($pages)
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertHasNoFormErrors();

    foreach ($pages as $page) {
        assertSoftDeleted($page, ['id' => $page->id]);
    }
});

it('can replicate page', function (): void {
    $page = Page::factory()->createOne();

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->callAction(
            TestAction::make(ReplicatePageAction::class)->table($page),
            data: [
                'translations' => $page->site->languages->mapWithKeys(fn (Language $language): array => [
                    (string) Str::uuid() => [
                        'language_id' => $language->getKey(),
                        'title' => $page->name,
                        'meta' => [
                            'slug' => Str::slug($page->name),
                        ],
                    ],
                ])->all(),
            ],
        )
        ->assertHasNoFormErrors()
        ->assertCountTableRecords(2);

    assertDatabaseHas('pages', [
        'name' => $page->name . ' (2)',
    ]);
});

it('hides the URL line under each page title when the admin setting turns it off', function (): void {
    $site = Site::factory()
        ->withTranslations(siteDomainData: ['scheme' => 'https', 'domain' => 'example.test', 'path' => null])
        ->createOne();
    $page = Page::factory()->site($site)->withTranslations()->createOne(['name' => 'Welcome page']);
    $page->pageUrls()->whereNull('type')->update(['url' => '/welcome-line']);

    $summaryText = static function (): string {
        $html = Livewire::test(ListPages::class)->assertSuccessful()->html();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        return collect($document->querySelectorAll('.capell-page-summary'))
            ->map(fn (Element $summary): string => $summary->textContent ?? '')
            ->first(fn (string $text): bool => str_contains($text, 'Welcome page')) ?? '';
    };

    expect($summaryText())->toContain('/welcome-line');

    $settings = AdminSettings::instance();
    $settings->show_page_list_urls = false;
    $settings->save();

    expect($summaryText())->toContain('Welcome page')->not->toContain('/welcome-line');
});

it('sorts pages by the name of their parent', function (string $direction, array $order): void {
    $site = Site::factory()->createOne();
    $beta = Page::factory()->site($site)->createOne(['name' => 'Beta']);
    $alpha = Page::factory()->site($site)->createOne(['name' => 'Alpha']);
    $children = [
        'under Beta' => Page::factory()->site($site)->createOne(['name' => 'One', 'parent_id' => $beta->getKey()]),
        'under Alpha' => Page::factory()->site($site)->createOne(['name' => 'Two', 'parent_id' => $alpha->getKey()]),
    ];

    Livewire::test(ListPages::class)
        ->toggleAllTableColumns()
        ->sortTable('parent.name', $direction)
        ->assertCanSeeTableRecords(array_map(static fn (string $child): Page => $children[$child], $order), inOrder: true);
})->with([
    'A to Z' => ['asc', ['under Alpha', 'under Beta']],
    'Z to A' => ['desc', ['under Beta', 'under Alpha']],
]);
