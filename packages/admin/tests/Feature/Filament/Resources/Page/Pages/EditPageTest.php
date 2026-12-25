<?php

declare(strict_types=1);

use Capell\Admin\Actions\ExtractContentFromBlocksAction;
use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Enums\AdminFormActionPositionEnum;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Admin\Filament\Components\Forms\Page\ContentEditor;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\ResultsPageConfigurator;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager;
use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\ChildrenRelationManager;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Admin\Tests\Fixtures\Models\FlatPage;
use Capell\Admin\Tests\Fixtures\Widgets\FormattedFieldFilamentWidget;
use Capell\Core\Actions\Redirects\CreateAutomaticRedirectAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\assertSoftDeleted;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

use Sinnbeck\DomAssertions\Asserts\AssertElement;
use Sinnbeck\DomAssertions\Asserts\BaseAssert;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @param  Pageable<Page>  $page
 * @param  Collection<int, int>  $languages
 */
function setupPage(Pageable $page, Collection $languages): void
{
    $languages->each(function (int $languageId) use ($page): void {
        $page->translations()->save(
            Translation::factory()->make([
                'language_id' => $languageId,
                'title' => Str::title($page->name . ' ' . $languageId),
            ]),
        );
    });

    $page->refresh();
}

/**
 * Every header action name, including the ones under More.
 *
 * @return list<string>
 */
function flatHeaderActionNames(EditPage $component): array
{
    return array_values(collect($component->getCachedHeaderActions())
        ->flatMap(fn (object $action): array => $action instanceof ActionGroup
            ? array_keys($action->getFlatActions())
            : [(string) $action->getName()])
        ->all());
}

/**
 * @return array{canonical: PageUrl, redirect: PageUrl}
 */
function createPageUrlHistory(Page $page, string $canonicalUrl = '/current-page', string $redirectUrl = '/old-page'): array
{
    $canonical = $page->pageUrls()
        ->whereNull('type')
        ->where('language_id', $page->site->language_id)
        ->firstOrFail();

    $canonical->update(['url' => $canonicalUrl]);

    expect(CreateAutomaticRedirectAction::run($page, $page->site->language, $redirectUrl, $canonicalUrl))->toBeTrue();

    $redirect = PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->where('url', $redirectUrl)
        ->firstOrFail();

    return [
        'canonical' => $canonical->refresh(),
        'redirect' => $redirect,
    ];
}

function arrangePageUrlHistory(EditPage $component, PageUrl $canonical, PageUrl $redirect): void
{
    $component->record
        ->setRelation('pageUrls', collect([$redirect, $canonical]))
        ->setRelation('pageUrl', $canonical);
}

it('routes Page edit stable content and actions through the authenticated context', function (): void {
    $page = Page::factory()->createOne();
    foreach (['View:Page', 'Update:Page'] as $permissionName) {
        Permission::findOrCreate($permissionName, 'web');
    }

    $permission = Permission::create(['name' => 'Use:PageEditStableZones', 'guard_name' => 'web']);
    $user = test()->createUserWithPermission(['View:Page', 'Update:Page']);
    $user->assignedSiteIds = collect([$page->site_id]);

    test()->actingAs($user);

    /** @var array<string, AdminZoneContextData> $seenContexts */
    $seenContexts = [];
    $registry = resolve(AdminZoneRegistry::class);

    $registry->register(new AdminZoneContributionData(
        zone: AdminZone::PageEditContentBefore,
        key: 'tests.page-edit.content',
        resolver: static function (AdminZoneContextData $context) use (&$seenContexts): array {
            $seenContexts['content'] = $context;

            return [Section::make('stable_page_edit_content')];
        },
        permission: $permission->name,
    ));
    $registry->register(new AdminZoneContributionData(
        zone: AdminZone::PageEditFormActions,
        key: 'tests.page-edit.action',
        resolver: static function (AdminZoneContextData $context) use (&$seenContexts): array {
            $seenContexts['action'] = $context;

            return [Action::make('stablePageEditAction')];
        },
        permission: $permission->name,
    ));

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->assertSuccessful()->instance();

    assert($component instanceof EditPage);

    expect(flatHeaderActionNames($component))->not->toContain('stablePageEditAction');

    $user->givePermissionTo($permission);

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->assertSuccessful()->instance();

    assert($component instanceof EditPage);

    $content = $component->content(Schema::make())->getComponents();
    $formActionNames = flatHeaderActionNames($component);
    $seenContentRecord = $seenContexts['content']->record;
    $seenActionRecord = $seenContexts['action']->record;

    assert($seenContentRecord instanceof Page);
    assert($seenActionRecord instanceof Page);

    expect($formActionNames)->toContain('stablePageEditAction')
        ->and(collect($content)->contains(fn (object $contentComponent): bool => $contentComponent instanceof Section))->toBeTrue()
        ->and($seenContexts['content']->user)->toBe(test()->authenticatedUser())
        ->and($seenContentRecord->getKey())->toBe($page->getKey())
        ->and($seenContexts['content']->subject)->toBe($component)
        ->and($seenContexts['action']->user)->toBe(test()->authenticatedUser())
        ->and($seenActionRecord->getKey())->toBe($page->getKey())
        ->and($seenContexts['action']->subject)->toBe($component);
});

it('enables Filament unsaved changes alerts for admin editing', function (): void {
    $page = Page::factory()->createOne();

    get(PageResource::getUrl('edit', [
        'record' => $page,
    ]))->assertSuccessful();

    expect(FilamentPanels::get('admin')->hasUnsavedChangesAlerts())->toBeTrue();
});

it('offers Add sub-page in the empty Sub-pages table, opening the editor create action under this page', function (): void {
    $page = Page::factory()->createOne();

    Livewire::test(ChildrenRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class])
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.no_child_pages'))
        ->assertSee(__('capell-admin::button.add_sub_page'))
        ->assertSeeHtml("mountAction('create', { parent_id: " . $page->getKey() . ' })');
});

it('renders the typed Blocks page-body editor for a page-level content structure override', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()
        ->recycle($language)
        ->withTranslations($language, contentStructure: ContentStructure::Blocks)
        ->createOne([
            'content_structure_override' => ContentStructure::Blocks->value,
        ]);

    get(PageResource::getUrl('edit', [
        'record' => $page,
    ]))
        ->assertSuccessful()
        ->assertSee('fi-fo-builder', false)
        ->assertSee(__('capell-admin::button.add_content_block'))
        ->assertDontSee('layout-builder-visual-toolbar', false);
});

it('can render page when its layout has been deleted', function (): void {
    $page = Page::factory()->createOne();
    $page->layout->delete();

    // The layout was moved out of the header into the form, so a deleted layout no
    // longer surfaces a header health chip — the page must still render gracefully.
    get(PageResource::getUrl('edit', [
        'record' => $page,
    ]))
        ->assertSuccessful();
});

it('edit page hides authoring surface markup', function (string $editingMode): void {
    Queue::fake();

    $type = Blueprint::factory()->page()->create([
        'meta' => [
            'editing_mode' => $editingMode,
        ],
    ]);
    $page = Page::factory()->type($type)->create();

    $response = get(PageResource::getUrl('edit', [
        'record' => $page,
    ]))->assertSuccessful();

    $response->assertDontSee('authoring-surface');
})->with([
    'title, content and layout' => ['simple_visual'],
    'title and content' => ['simple'],
    'title and layout' => ['layout_first'],
]);

it('shows page state and a switched-off page url as plain text in the edit page subheading', function (): void {
    $site = Site::factory()
        ->withTranslations(siteDomainData: [
            'scheme' => 'https',
            'domain' => 'example.test',
            'path' => null,
        ])
        ->createOne(['name' => 'Marketing <Site>']);
    $layout = Layout::factory()
        ->site($site)
        ->createOne(['name' => 'Landing <Layout>']);
    $page = Page::factory()
        ->site($site)
        ->for($layout)
        ->createOne(['name' => 'Context page']);

    PageUrl::factory()
        ->site($site)
        ->page($page)
        ->language($site->language)
        ->createOne(['url' => '/context-page', 'status' => false]);

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->instance();

    $subheading = $component->getSubheading();

    expect($subheading)->toBeInstanceOf(Htmlable::class);
    assert($subheading instanceof Htmlable);

    // Site, Page type, and Layout remain in the form; the header surfaces state
    // and the URL, which is a link only while visitors can open the page.
    expect($subheading->toHtml())
        ->toContain(__('capell-admin::table.page_availability_no_active_url'))
        ->toContain(__('capell-admin::table.url'))
        ->toContain('https://example.test/context-page')
        ->not->toContain('<a href="https://example.test/context-page"')
        ->not->toContain(__('capell-admin::table.site'))
        ->not->toContain(__('capell-admin::generic.page_type'))
        ->not->toContain(__('capell-admin::table.layout'))
        ->not->toContain('/sites/' . $site->getKey())
        ->not->toContain('/layouts/' . $layout->getKey());
});

it('uses the canonical page url in the edit page subheading when redirects exist', function (): void {
    $site = Site::factory()
        ->withTranslations(siteDomainData: [
            'scheme' => 'https',
            'domain' => 'example.test',
            'path' => null,
        ])
        ->createOne();
    $page = Page::factory()
        ->site($site)
        ->withTranslations()
        ->createOne();
    $urls = createPageUrlHistory($page);

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    arrangePageUrlHistory($component, $urls['canonical'], $urls['redirect']);

    $subheading = $component->getSubheading();

    expect($subheading)->toBeInstanceOf(Htmlable::class);
    assert($subheading instanceof Htmlable);

    expect($subheading->toHtml())
        ->toContain('https://example.test/current-page')
        ->toContain('<a href="https://example.test/current-page"')
        ->not->toContain('https://example.test/old-page');
});

it('renders the edit page without a canonical page url', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->delete();

    expect($page->fresh()?->pageUrl)->toBeNull();

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful();

    $component->assertSee(__('capell-admin::table.page_health_missing_url'));

    $method = new ReflectionMethod(EditPage::class, 'getSavedNotification');
    $notification = $method->invoke($component->instance());

    throw_unless($notification instanceof Notification, RuntimeException::class, 'Expected a saved notification from EditPage.');

    expect(collect($notification->getActions())
        ->first(fn (mixed $action): bool => $action instanceof Action && $action->getName() === 'view-page'))
        ->toBeNull();
});

it('offers no Preview when nothing installed can draw the page', function (): void {
    Livewire::test(EditPage::class, ['record' => Page::factory()->pending()->createOne()->getRouteKey()])
        ->assertSuccessful()
        ->assertActionHidden('previewDraftPage');
});

it('offers Preview on draft and live pages', function (): void {
    app()->instance(ThemePreviewRendererInterface::class, Mockery::mock(ThemePreviewRendererInterface::class));
    Route::get('/admin/preview/page/{page}', fn (): string => 'Preview')
        ->name('capell.admin.preview-page');

    $draft = Page::factory()->pending()->createOne();
    $published = Page::factory()->createOne(['visible_from' => now()->subDay()]);

    Livewire::test(EditPage::class, [
        'record' => $draft->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertActionVisible('previewDraftPage');

    Livewire::test(EditPage::class, [
        'record' => $published->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertActionVisible('previewDraftPage');
});

it('labels the primary button Publish on a live page, with no Save version and no tooltip covering the top bar', function (): void {
    $page = Page::factory()->createOne([
        'visible_from' => now()->subDay(),
        'visible_until' => null,
    ]);

    $livewire = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertActionVisible('save')
        ->assertActionHasLabel('save', __('capell-admin::button.publish'))
        ->assertActionHidden('saveDraft');

    expect($livewire->instance()->getAction('save')?->getTooltip())->toBeNull();
});

it('labels the primary button Publish only on a draft page', function (): void {
    $page = Page::factory()->createOne([
        'visible_from' => now()->addCentury(),
        'visible_until' => null,
    ]);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertActionVisible('save')
        ->assertActionHasLabel('save', __('capell-admin::button.publish'))
        ->assertActionVisible('saveDraft');
});

it('saves a scheduled page with Publish and leaves its date alone', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->addWeek()->startOfMinute(), 'visible_until' => null]);
    $visibleFrom = $page->visible_from?->toDateTimeString();

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertActionVisible('save')
        ->assertActionHasLabel('save', __('capell-admin::button.publish'))
        ->assertActionHidden('saveDraft')
        ->fillForm(['name' => 'Edited without publishing'])
        ->callAction('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified(__('capell-admin::message.published_notification'));

    $page->refresh();

    expect($page->name)->toBe('Edited without publishing')
        ->and($page->visible_from?->toDateTimeString())->toBe($visibleFrom)
        ->and($page->visible_until)->toBeNull();
});

it('puts an expired page back on the site with Publish, clearing its end date', function (): void {
    $page = Page::factory()->withTranslations()->createOne([
        'visible_from' => now()->subMonth()->startOfMinute(),
        'visible_until' => now()->subDay()->startOfMinute(),
    ]);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertActionVisible('save')
        ->assertActionHasLabel('save', __('capell-admin::button.publish'))
        ->assertActionVisible('saveDraft')
        ->fillForm(['name' => 'Edited and published'])
        ->callAction('save')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.published_notification'));

    $page->refresh();

    expect($page->name)->toBe('Edited and published')
        ->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and($page->visible_until)->toBeNull();
});

// Unpublish / cancel-scheduled-unpublish moved off the EditPage form into the
// standalone PublishStatusPanel Livewire component; that behaviour and its
// visibility gating are covered in PublishStatusPanelTest.

it('acquires a content lock when an editor opens a page', function (): void {
    $page = Page::factory()->createOne();

    get(PageResource::getUrl('edit', [
        'record' => $page,
    ]))
        ->assertSuccessful()
        ->assertSee('data-capell-content-lock-heartbeat', false)
        ->assertSee(__('capell-admin::scratch_drafts.local_available'))
        ->assertSee(__('capell-admin::message.content_lock_read_only'))
        ->assertSee(__('capell-admin::button.take_over_content_lock'));

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertActionHidden('take-over-content-lock');

    assertDatabaseHas(ContentLock::class, [
        'user_id' => test()->authenticatedUser()->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
    ]);
});

it('refreshes an owned page content lock from the admin heartbeat endpoint', function (): void {
    $page = Page::factory()->createOne();

    Date::setTestNow('2026-05-31 10:00:00');

    ContentLock::query()->create([
        'user_id' => test()->authenticatedUser()->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => Date::now()->addMinute(),
    ]);

    post(route('capell-admin.api.pages.content-lock.heartbeat', ['page' => $page]))
        ->assertSuccessful()
        ->assertJsonPath('expires_at', '2026-05-31T10:15:00+00:00');

    expect(ContentLock::query()->sole()->expires_at->toDateTimeString())->toBe('2026-05-31 10:15:00');

    Date::setTestNow();
});

it('does not take over another editor page content lock from the heartbeat endpoint', function (): void {
    $page = Page::factory()->createOne();
    $owner = test()->createUser(['name' => 'Ben']);

    Date::setTestNow('2026-05-31 10:00:00');

    ContentLock::query()->create([
        'user_id' => $owner->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => Date::now()->addMinutes(15),
    ]);

    post(route('capell-admin.api.pages.content-lock.heartbeat', ['page' => $page]))
        ->assertConflict()
        ->assertJsonPath('message', __('capell-admin::message.content_lock_conflict'))
        ->assertJsonPath('holder', $owner->name);

    expect(ContentLock::query()->sole()->user_id)->toBe($owner->getKey());

    Date::setTestNow();
});

it('releases only the current editors page content lock from the admin release endpoint', function (): void {
    $page = Page::factory()->createOne();
    $otherPage = Page::factory()->createOne();
    $owner = test()->createUser(['name' => 'Ben']);

    ContentLock::query()->create([
        'user_id' => test()->authenticatedUser()->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => now()->addMinutes(15),
    ]);

    ContentLock::query()->create([
        'user_id' => $owner->getKey(),
        'model_type' => $otherPage->getMorphClass(),
        'model_id' => $otherPage->getKey(),
        'expires_at' => now()->addMinutes(15),
    ]);

    post(route('capell-admin.api.pages.content-lock.release', ['page' => $page]))
        ->assertSuccessful()
        ->assertJsonPath('released', true);

    assertDatabaseMissing(ContentLock::class, [
        'user_id' => test()->authenticatedUser()->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
    ]);

    assertDatabaseHas(ContentLock::class, [
        'user_id' => $owner->getKey(),
        'model_type' => $otherPage->getMorphClass(),
        'model_id' => $otherPage->getKey(),
    ]);
});

it('warns and blocks saves while another editor has an active page lock', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Original Name']);
    $owner = test()->createUser(['name' => 'Ben']);
    $otherEditor = test()->createUserWithRole('super_admin', ['name' => 'Other Editor']);

    Date::setTestNow('2026-05-31 10:00:00');

    ContentLock::query()->create([
        'user_id' => $owner->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => Date::now()->addMinutes(15),
    ]);

    test()->actingAs($otherEditor);

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertNotNotified(__('capell-admin::message.content_lock_active', ['name' => 'Ben']))
        ->assertSee(__('capell-admin::message.content_lock_held_by', ['name' => 'Ben']))
        ->assertDontSee(__('capell-admin::message.content_lock_read_only'))
        ->assertSee(__('capell-admin::button.take_over_content_lock'));

    FilamentNotificationSnapshots::pull();

    $component
        ->set('data', [])
        ->call('save')
        ->assertNotified(__('capell-admin::message.content_lock_not_saved', ['name' => 'Ben']));

    expect($page->refresh()->name)->toBe('Original Name')
        ->and(ContentLock::query()->first()?->user_id)->toBe($owner->getKey());

    Date::setTestNow();
});

it('lets an editor explicitly take over an active page lock', function (): void {
    $page = Page::factory()->createOne();
    $owner = test()->createUser(['name' => 'Ben']);
    $otherEditor = test()->createUserWithRole('super_admin', ['name' => 'Other Editor']);

    Date::setTestNow('2026-05-31 10:00:00');

    ContentLock::query()->create([
        'user_id' => $owner->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => Date::now()->addMinutes(15),
    ]);

    test()->actingAs($otherEditor);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertActionVisible('take-over-content-lock')
        ->callAction('take-over-content-lock')
        ->assertHasNoActionErrors()
        ->assertDispatched('content-lock-taken-over', pageId: $page->getKey())
        ->assertNotified(__('capell-admin::message.content_lock_taken_over'));

    $lock = ContentLock::query()->sole();

    expect($lock->user_id)->toBe($otherEditor->getKey())
        ->and($lock->model_type)->toBe($page->getMorphClass())
        ->and($lock->model_id)->toBe($page->getKey())
        ->and($lock->expires_at->toDateTimeString())->toBe('2026-05-31 10:15:00');

    Date::setTestNow();
});

it('rechecks page update authorization when taking over an active page lock', function (): void {
    $page = Page::factory()->createOne();
    $owner = test()->createUser(['name' => 'Ben']);

    Permission::findOrCreate('Update:Page');
    $otherEditor = test()->createUser(['name' => 'Read-only Editor']);

    Date::setTestNow('2026-05-31 10:00:00');

    ContentLock::query()->create([
        'user_id' => $owner->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => Date::now()->addMinutes(15),
    ]);

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->assertSuccessful()->assertActionVisible('take-over-content-lock');

    test()->actingAs($otherEditor);

    expect(Gate::forUser($otherEditor)->denies('update', $page))->toBeTrue();

    expect(fn (): mixed => $component->callAction('take-over-content-lock'))
        ->toThrow(ErrorException::class);

    expect(ContentLock::query()->sole()->user_id)->toBe($owner->getKey());

    Date::setTestNow();
});

it('loads the page details and keeps no save buttons below the form', function (): void {
    $page = Page::factory()->createOne(['visible_until' => null]);

    $livewire = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSchemaStateSet([
            'name' => $page->name,
            'blueprint_id' => $page->blueprint->getKey(),
            'layout_id' => $page->layout->getKey(),
            'site_id' => $page->site->getKey(),
        ]);

    $component = $livewire->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    $formActionNames = (array) new ReflectionMethod($component, 'getFormActions')->invoke($component);

    $headerActionNames = collect($component->getCachedHeaderActions())
        ->map(fn (object $action): ?string => $action instanceof ActionGroup ? 'actionGroup' : filamentObjectName($action))
        ->filter()
        ->values()
        ->all();

    expect($formActionNames)->toBe([])
        ->and($headerActionNames)->toContain('save')
        ->and($headerActionNames)->not->toContain('cancel');
});

it('groups the contributed sitemap action and omits contributed block conversion', function (): void {
    // The real sitemap action is contributed by the site-discovery package's
    // ResourceHeaderActionExtender. That package is not loaded in the admin test
    // suite, so register an equivalent fake to exercise the EditPage partition logic.
    app()->bind('test-sitemap-header-extender', fn (): ResourceHeaderActionExtender => new class implements ResourceHeaderActionExtender
    {
        public function supports(string $pageClass): bool
        {
            return $pageClass === EditPage::class;
        }

        /** @return array<int, Action> */
        public function actions(): array
        {
            return [
                Action::make('sitemap')
                    ->label('Sitemap'),
                Action::make('convertContentToBlocks')
                    ->label(__('capell-admin::button.convert_to_content_blocks')),
            ];
        }
    });

    app()->tag(['test-sitemap-header-extender'], ResourceHeaderActionExtender::TAG);

    $page = Page::factory()->withTranslations()->create();

    $livewire = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->assertSuccessful();

    $component = $livewire->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    $headerActions = collect($component->getCachedHeaderActions());

    $topLevelNames = $headerActions
        ->reject(fn (object $action): bool => $action instanceof ActionGroup)
        ->map(fn (object $action): ?string => $action->getName())
        ->all();

    expect($topLevelNames)->not->toContain('sitemap')
        ->not->toContain('convertContentToBlocks');

    $nestedNames = $headerActions
        ->filter(fn (object $action): bool => $action instanceof ActionGroup)
        ->flatMap(fn (ActionGroup $group): array => array_keys($group->getFlatActions()))
        ->all();

    expect($nestedNames)->toContain('sitemap');
});

it('hides the publishing revisions link in the History drawer when there are none', function (): void {
    Route::get('/admin/pages/{record}/history', fn (): string => '')
        ->name('filament.admin.resources.pages.history');

    app()->instance('capell.workspace.page-draft-handler', new class
    {
        /** @param Pageable<Page> $record */
        public function countDrafts(Pageable $record): int
        {
            return 0;
        }
    });

    $page = Page::factory()->createOne();

    $livewire = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->assertSuccessful();

    $component = $livewire->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    expect(flatHeaderActionNames($component))->not->toContain('revisions');

    $livewire->assertActionHidden([EditPage::VERSION_HISTORY_ACTION, 'revisions']);
});

it('shows the publishing revisions link in the History drawer when a revision exists', function (): void {
    Route::get('/admin/pages/{record}/history', fn (): string => '')
        ->name('filament.admin.resources.pages.history');

    app()->instance('capell.workspace.page-draft-handler', new class
    {
        /** @param Pageable<Page> $record */
        public function countDrafts(Pageable $record): int
        {
            return 1;
        }
    });

    $page = Page::factory()->createOne();

    $livewire = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->assertSuccessful();

    $component = $livewire->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    // The old Revisions entry under More is folded into History.
    expect(flatHeaderActionNames($component))->not->toContain('revisions')
        ->toContain(EditPage::VERSION_HISTORY_ACTION);

    $livewire->assertActionVisible([EditPage::VERSION_HISTORY_ACTION, 'revisions'])
        ->assertActionHasLabel([EditPage::VERSION_HISTORY_ACTION, 'revisions'], __('capell-admin::button.revisions', ['count' => 1]));
});

it('shows one set of save buttons, in the header, whichever form action position is set', function (AdminFormActionPositionEnum $position): void {
    $settings = AdminSettings::instance();
    $settings->form_action_position = $position;
    $settings->save();

    $page = Page::factory()->createOne(['visible_from' => now()->addDay(), 'visible_until' => null]);

    $livewire = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->assertSuccessful();

    $component = $livewire->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    $names = flatHeaderActionNames($component);

    expect(new ReflectionMethod($component, 'getFormActions')->invoke($component))->toBe([])
        ->and(array_count_values($names)['save'] ?? 0)->toBe(1)
        ->and(array_count_values($names)['saveDraft'] ?? 0)->toBe(1)
        ->and($names)->not->toContain('cancel');
})->with(AdminFormActionPositionEnum::cases());

it('can save', function (PageTypeEnum $pageTypeEnum): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $languages = $site->siteDomains->map->language_id;

    $pageType = $pageTypeEnum->createPageType();

    $page = Page::factory()->site($site)->type($pageType)->create();
    setupPage($page, $languages);

    $newData = Page::factory()
        ->site($site)
        ->make();

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => $newData->name,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh())
        ->name->toBe($newData->name)
        ->site_id->toBe($newData->site->getKey());
})->with(PageTypeEnum::cases());

it('can edit database-backed page fields from the admin form', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $languages = $site->siteDomains->map->language_id;

    $layout = $site->layouts()->save(Layout::factory()->make());
    $newLayout = $site->layouts()->save(Layout::factory()->make());
    $type = Blueprint::factory()->page()->create();
    $newType = Blueprint::factory()->page()->create();
    $parent = Page::factory()->site($site)->type($type)->layout($layout)->create();
    setupPage($parent, $languages);

    $page = Page::factory()
        ->site($site)
        ->type($type)
        ->layout($layout)
        ->parent($parent)
        ->create([
            'name' => 'Database Backed Page',
            'order' => 4,
            'meta' => [
                'show_hero' => true,
                'header_over_hero' => false,
                'hero_style' => 'default',
                'hero_height' => 'min(760px, 92vh)',
                'hero_asset_source' => 'element',
            ],
            'visible_from' => now()->subDay(),
            'visible_until' => now()->addMonth(),
        ]);
    setupPage($page, $languages);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        // Hero options belong to the optional hero package, not the default editor.
        ->assertDontSeeText(['Hero style', 'Hero height', 'Add hero'])
        ->assertSchemaStateSet(function (array $state) use ($layout, $parent, $site, $type): array {
            expect($state['name'])->toBe('Database Backed Page')
                ->and((int) $state['site_id'])->toBe($site->getKey())
                ->and((int) $state['parent_id'])->toBe($parent->getKey())
                ->and((int) $state['blueprint_id'])->toBe($type->getKey())
                ->and((int) $state['layout_id'])->toBe($layout->getKey());

            return [];
        })
        ->fillForm([
            'name' => 'Database Backed Page Edited',
            'parent_id' => null,
            'blueprint_id' => $newType->getKey(),
            'layout_id' => $newLayout->getKey(),
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $updatedPage = $page->refresh();

    expect($updatedPage)
        ->name->toBe('Database Backed Page Edited')
        ->parent_id->toBeNull()
        ->blueprint_id->toBe($newType->getKey())
        ->layout_id->toBe($newLayout->getKey())
        // Page order is set where pages are listed; the editor keeps it.
        ->order->toBe(4)
        // Hero settings saved earlier (by the hero package or an import) survive a save without it.
        ->meta->toMatchArray([
            'show_hero' => true,
            'header_over_hero' => false,
            'hero_style' => 'default',
            'hero_height' => 'min(760px, 92vh)',
            'hero_asset_source' => 'element',
        ]);

    // visible_from / visible_until are no longer edited via the main form — the
    // PublishStatusPanel owns them now — so they retain their created values.
    expect($updatedPage->visible_until)->toBeInstanceOf(DateTimeInterface::class);
});

it('can save with parent', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $languages = $site->siteDomains->map->language_id;

    $page = Page::factory()->site($site)->create();
    setupPage($page, $languages);

    $parent = Page::factory()->site($site)->create();
    setupPage($parent, $languages);

    $newData = Page::factory()
        ->parent($parent)
        ->site($site)
        ->make();

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => $newData->name,
            'parent_id' => $newData->parent->getKey(),
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh())
        ->name->toBe($newData->name)
        ->parent_id->toBe($newData->parent->getKey())
        ->site_id->toBe($newData->site->getKey());
});

it('prevents assigning a parent page that is missing one of the edited page languages', function (): void {
    $english = Language::factory()->create(['code' => 'en', 'name' => 'English']);
    $french = Language::factory()->create(['code' => 'fr', 'name' => 'French']);
    $site = Site::factory()
        ->recycle($english)
        ->withTranslations([$english, $french])
        ->create();
    $type = Blueprint::factory()->page()->create();

    $parent = Page::factory()->site($site)->type($type)->create(['name' => 'Parent']);
    $parent->translations()->save(Translation::factory()->language($english)->make());

    $page = Page::factory()->site($site)->type($type)->create(['name' => 'Child']);
    $page->translations()->saveMany([
        Translation::factory()->language($english)->make(),
        Translation::factory()->language($french)->make(),
    ]);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'parent_id' => $parent->getKey(),
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.page_language_parent', ['name' => 'French']));

    expect($page->refresh()->parent_id)->toBeNull();
});

it('save home page', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $languages = $site->siteDomains->map->language_id;

    $page = Page::factory()->site($site)->pending()->home()->create();
    setupPage($page, $languages);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertFormFieldDoesNotExist('parent_id')
        ->call('save')
        ->assertHasNoFormErrors();

    // A plain Save keeps a draft a draft. Going live is the explicit Publish now
    // action on the publish panel.
    expect($page->refresh()->isPending())->toBeTrue();
});

it('keeps the draft visibility date when a draft page is saved with a plain save', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $languages = $site->siteDomains->map->language_id;

    $page = Page::factory()->site($site)->pending()->create();
    setupPage($page, $languages);
    $draftVisibleFrom = $page->refresh()->visible_from;

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->fillForm(['name' => 'Renamed draft'])
        ->call('save')
        ->assertHasNoFormErrors();

    $page->refresh();

    expect($page->name)->toBe('Renamed draft')
        ->and($page->isPending())->toBeTrue()
        ->and($page->visible_from?->equalTo($draftVisibleFrom))->toBeTrue();
});

it('still lets the explicit publish action take a saved draft live', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $languages = $site->siteDomains->map->language_id;

    $page = Page::factory()->site($site)->pending()->create();
    setupPage($page, $languages);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->call('save')->assertHasNoFormErrors();

    expect($page->refresh()->isPending())->toBeTrue();

    Livewire::test(PublishStatusPanel::class, [
        'recordClass' => Page::class,
        'recordId' => $page->getKey(),
    ])->callAction('publishNow');

    expect($page->refresh()->isPending())->toBeFalse();
});

it(
    'save page with custom configurator',
    /** @param class-string<ConfiguratorInterface> $configurator */
    function (string $configurator): void {
        $site = Site::factory()->hasSiteDomains()->create();
        $languages = $site->siteDomains->map->language_id;

        $page = Page::factory()
            ->site($site)
            ->for(Blueprint::factory()->page()->admin('configurator', $configurator::getKey()))
            ->create();
        setupPage($page, $languages);

        Livewire::test(EditPage::class, [
            'record' => $page->getRouteKey(),
        ])
            ->assertSuccessful()
            ->call('save')
            ->assertHasNoFormErrors();
    },
)->with([
    [DefaultPageConfigurator::class],
    [LandingPageConfigurator::class],
    [ResultsPageConfigurator::class],
]);

it('can delete', function (): void {
    $page = Page::factory()->createOne();

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->callAction(DeleteAction::class)
        ->assertHasNoFormErrors();

    assertSoftDeleted($page, ['id' => $page->id]);
});

it('shows the page permalink and compact slug edit control from slug input', function (): void {
    $language = Language::factory()->state(['locale' => 'en'])->create();
    $site = Site::factory()->language($language)->withTranslations()->create();
    $parent = Page::factory()->site($site)->withTranslations()->create();
    $page = Page::factory()->site($site)->parent($parent)->withTranslations()->create();

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertElementExists(
            '.page-title-with-slug-input',
            fn (AssertElement $elm): BaseAssert => $elm->find(
                'a.page-title-with-slug-link',
                fn (AssertElement $link): BaseAssert => $link->has('href', $page->pageUrl->full_url),
            )->find(
                'button.page-title-with-slug-edit-slug',
                fn (AssertElement $button): BaseAssert => $button->containsText(__('capell-admin::generic.permalink_action_edit')),
            ),
        );
});

it('constrains the edit page sidebar and translation tabs', function (): void {
    $language = Language::factory()->state(['locale' => 'en'])->create();
    $site = Site::factory()->language($language)->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSeeHtml('fixed-sidebar__wrapper')
        ->assertSeeHtml('fixed-sidebar__main');
});

it('saves translation SEO text', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations()->create();

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            sprintf('translations.record-%d.meta.title', $page->translation->id) => 'Custom SEO title',
            sprintf('translations.record-%d.meta.description', $page->translation->id) => 'Custom SEO description.',
            sprintf('translations.record-%d.meta.keywords', $page->translation->id) => 'capell, cms',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $translation = $page->translation->refresh();

    expect($translation->meta)
        ->toMatchArray([
            'title' => 'Custom SEO title',
            'description' => 'Custom SEO description.',
            'keywords' => 'capell, cms',
        ]);
});

it('escapes select changer labels', function (): void {
    $parent = Page::factory()
        ->withTranslations()
        ->create(['name' => 'Parent <script>alert(1)</script>']);

    $page = Page::factory()
        ->parent($parent)
        ->withTranslations()
        ->create(['name' => 'Page <script>alert(2)</script>']);

    $component = new ReflectionClass(EditPage::class)->newInstanceWithoutConstructor();
    $method = new ReflectionClass(EditPage::class)->getMethod('selectChangerItemLabel');

    $label = $method->invoke($component, $page->load('ancestors'))->toHtml();

    expect($label)
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('<script>alert(2)</script>')
        ->toContain(e(Str::limit($parent->name, 30)))
        ->toContain('Page &lt;script&gt;alert(2)&lt;/script&gt;');
});

it('updates mounted layout state and removes aggregate count attributes before saving', function (): void {
    $layout = Layout::factory()->createOne();
    $newLayout = Layout::factory()->createOne();
    $page = Page::factory()
        ->layout($layout)
        ->withTranslations()
        ->children()
        ->createOne();

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    $component->layoutUpdated($newLayout->getKey());

    $recordWithCounts = $page->fresh()->loadCount('children');

    expect(data_get($component->data, 'layout_id'))->toBe($newLayout->getKey())
        ->and($component->record->layout_id)->toBe($newLayout->getKey())
        ->and($component->record->relationLoaded('layout'))->toBeTrue()
        ->and($recordWithCounts->getAttributes())->toHaveKey('children_count');

    $component->stripCountAttributes($recordWithCounts);

    expect($recordWithCounts->getAttributes())->not->toHaveKey('children_count');
});

it('accepts unchanged parent language state and reports invalid draft handlers clearly', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    $parent = Page::factory()
        ->site($site)
        ->withTranslations()
        ->createOne();
    $page = Page::factory()
        ->site($site)
        ->parent($parent)
        ->withTranslations()
        ->createOne();

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    $component->data['parent_id'] = $parent->getKey();

    $validateParentLanguages = new ReflectionMethod(EditPage::class, 'validateParentLanguages');

    expect($validateParentLanguages->invoke($component))->toBeTrue();

    app()->instance('capell.workspace.page-draft-handler', new class {});

    expect(function () use ($component): void {
        $component->saveAsDraft();
    })
        ->toThrow(InvalidArgumentException::class, 'Page draft handler method saveAsDraft is not callable.');
});

it('requires confirmation before adding redirects from the url change notification', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    $actionFactory = new ReflectionMethod(EditPage::class, 'addUrlRedirectNotificationAction');
    $action = $actionFactory->invoke($component);

    throw_unless($action instanceof Action, RuntimeException::class, 'Expected add redirect notification action.');

    expect($action->isConfirmationRequired())->toBeTrue()
        ->and($action->getModalDescription())->toBe(__('capell-admin::message.add_url_redirect_confirmation'));
});

it('warns when the page URL changes and clears the warning on the next save', function (): void {
    // The editor offers a redirect only where none is added automatically.
    config(['capell-redirects.auto_redirects.enabled' => false]);

    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations(slug: 'old-slug')->create();

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            sprintf('translations.record-%d.meta.slug', $page->translation->id) => 'new-slug',
        ])
        ->assertSchemaStateSet([
            sprintf('translations.record-%d.meta.slug', $page->translation->id) => 'new-slug',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.url_changed'));

    assertDatabaseHas(PageUrl::class, [
        'pageable_id' => $page->getKey(),
        'pageable_type' => $page->getMorphClass(),
        'language_id' => $language->getKey(),
        'url' => '/new-slug',
        'type' => null,
    ]);

    assertDatabaseCount(PageUrl::class, 1);

    $component
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified(__('capell-admin::message.url_changed'));

    $instance = $component->instance();

    throw_unless($instance instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    expect($instance->urlChanges)->toBe([])
        ->and($instance->descendantUrlChanges)->toBe([]);
});

it('does not show warning when url does not change', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations(slug: 'old-slug')->create();

    $originalUrl = $page->pageUrl()->where('language_id', $language->getKey())->value('url');

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified(__('capell-admin::message.url_changed'))
        ->dispatch('add-url-redirects', [$language->id => $originalUrl])
        ->assertNotNotified(__('capell-admin::message.url_redirects_added'));

    assertDatabaseCount(PageUrl::class, 1);
});

it('adds url redirect when url changes and user confirms', function (): void {
    // The editor offers a redirect only where none is added automatically.
    config(['capell-redirects.auto_redirects.enabled' => false]);

    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations(slug: 'old-slug')->create();

    $originalUrl = $page->pageUrl()->where('language_id', $language->getKey())->value('url');

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->fillForm([
            sprintf('translations.record-%d.meta.slug', $page->translation->id) => 'new-slug',
        ])
        ->assertSchemaStateSet([
            sprintf('translations.record-%d.meta.slug', $page->translation->id) => 'new-slug',
        ])
        ->assertSuccessful()
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.url_changed'))
        ->dispatch('add-url-redirects', [$language->id => $originalUrl])
        ->assertNotified(__('capell-admin::message.url_redirects_added'));

    assertDatabaseHas(PageUrl::class, [
        'pageable_id' => $page->getKey(),
        'pageable_type' => $page->getMorphClass(),
        'language_id' => $language->getKey(),
        'url' => '/new-slug',
        'type' => null,
    ]);

    assertDatabaseHas(PageUrl::class, [
        'pageable_id' => $page->getKey(),
        'pageable_type' => $page->getMorphClass(),
        'language_id' => $language->getKey(),
        'url' => $originalUrl,
        'type' => 'redirect',
    ]);

    assertDatabaseCount(PageUrl::class, 2);
});

it('records redirects for child and grandchild urls after reparenting a page through the editor', function (): void {
    // The editor offers a redirect only where none is added automatically.
    config(['capell-redirects.auto_redirects.enabled' => false]);

    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    $oldParent = Page::factory()->recycle($site)->recycle($language)->withTranslations(slug: 'old-parent')->createOne();
    $newParent = Page::factory()->recycle($site)->recycle($language)->withTranslations(slug: 'new-parent')->createOne();
    $page = Page::factory()
        ->recycle($site)
        ->recycle($language)
        ->parent($oldParent)
        ->withTranslations(slug: 'moved-page')
        ->createOne();
    $child = Page::factory()
        ->recycle($site)
        ->recycle($language)
        ->parent($page)
        ->withTranslations(slug: 'child')
        ->createOne();
    $grandchild = Page::factory()
        ->recycle($site)
        ->recycle($language)
        ->parent($child)
        ->withTranslations(slug: 'grandchild')
        ->createOne();

    $pageOldUrl = $page->pageUrl()->whereNull('type')->value('url');
    $childOldUrl = $child->pageUrl()->whereNull('type')->value('url');
    $grandchildOldUrl = $grandchild->pageUrl()->whereNull('type')->value('url');

    expect($pageOldUrl)->toBe('/old-parent/moved-page')
        ->and($childOldUrl)->toBe('/old-parent/moved-page/child')
        ->and($grandchildOldUrl)->toBe('/old-parent/moved-page/child/grandchild');

    $livewire = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->fillForm([
            'parent_id' => $newParent->getKey(),
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.url_changed'));

    $component = $livewire->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    $actionFactory = new ReflectionMethod(EditPage::class, 'addUrlRedirectNotificationAction');
    $action = $actionFactory->invoke($component);

    throw_unless($action instanceof Action, RuntimeException::class, 'Expected add redirect notification action.');

    expect($component->urlChanges)->toBe([
        $language->getKey() => $pageOldUrl,
    ])
        ->and($component->descendantUrlChanges)->toBe([
            $child->getKey() => [$language->getKey() => $childOldUrl],
            $grandchild->getKey() => [$language->getKey() => $grandchildOldUrl],
        ])
        ->and($action->isConfirmationRequired())->toBeTrue()
        ->and($action->getModalDescription())->toBe(__('capell-admin::message.add_url_redirect_confirmation_with_descendants', [
            'count' => 2,
        ]))
        ->and($action->getEvent())->toBe('add-url-redirects')
        ->and($action->getDispatchDirection())->toBe('to')
        ->and($action->getDispatchToComponent())->toBe($component->getName())
        ->and($action->getEventData())->toBe([
            $component->urlChanges,
            $component->descendantUrlChanges,
        ]);

    $livewire
        ->dispatch($action->getEvent(), ...$action->getEventData())
        ->assertNotified(__('capell-admin::message.url_redirects_added'));

    assertDatabaseHas(PageUrl::class, [
        'pageable_id' => $page->getKey(),
        'pageable_type' => $page->getMorphClass(),
        'language_id' => $language->getKey(),
        'url' => $pageOldUrl,
        'target_url' => '/new-parent/moved-page',
        'type' => 'redirect',
    ]);

    assertDatabaseHas(PageUrl::class, [
        'pageable_id' => $child->getKey(),
        'pageable_type' => $child->getMorphClass(),
        'language_id' => $language->getKey(),
        'url' => $childOldUrl,
        'target_url' => '/new-parent/moved-page/child',
        'type' => 'redirect',
    ]);

    assertDatabaseHas(PageUrl::class, [
        'pageable_id' => $grandchild->getKey(),
        'pageable_type' => $grandchild->getMorphClass(),
        'language_id' => $language->getKey(),
        'url' => $grandchildOldUrl,
        'target_url' => '/new-parent/moved-page/child/grandchild',
        'type' => 'redirect',
    ]);
});

it('requires page url create permission before adding url redirects from page edits', function (): void {
    // The editor offers a redirect only where none is added automatically.
    config(['capell-redirects.auto_redirects.enabled' => false]);

    foreach (['View:Page', 'Update:Page', 'Publish:Page', 'Create:PageUrl'] as $permission) {
        Permission::findOrCreate($permission);
    }

    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations(slug: 'old-slug')->create();
    $user = test()->createUserWithPermission(['View:Page', 'Update:Page', 'Publish:Page']);
    $user->assignedSiteIds = collect([$page->site_id]);

    test()->actingAs($user);

    $originalUrl = $page->pageUrl()->where('language_id', $language->getKey())->value('url');

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->fillForm([
            sprintf('translations.record-%d.meta.slug', $page->translation->id) => 'new-slug',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.url_changed'));

    expect($user->can('create', PageUrl::class))->toBeFalse();

    $component
        ->dispatch('add-url-redirects', [$language->id => $originalUrl])
        ->assertForbidden();

    assertDatabaseCount(PageUrl::class, 1);
});

it('ignores tampered redirect event payloads that were not recorded url changes', function (): void {
    // The editor offers a redirect only where none is added automatically.
    config(['capell-redirects.auto_redirects.enabled' => false]);

    $language = Language::factory()->createOne();
    $otherLanguage = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations(slug: 'old-slug')->create();

    $originalUrl = $page->pageUrl()->where('language_id', $language->getKey())->value('url');

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->fillForm([
            sprintf('translations.record-%d.meta.slug', $page->translation->id) => 'new-slug',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->dispatch('add-url-redirects', [
            $language->id => $originalUrl,
            $otherLanguage->id => '/not-a-recorded-change',
        ])
        ->assertNotified(__('capell-admin::message.url_redirects_added'));

    assertDatabaseHas(PageUrl::class, [
        'language_id' => $language->getKey(),
        'url' => $originalUrl,
        'type' => 'redirect',
    ]);

    expect(PageUrl::query()->where('language_id', $otherLanguage->getKey())->exists())->toBeFalse();
});

it('can save content string into blocks', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->withTranslations()->create();
    $content = $page->translation->content;

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->call('save')
        ->assertHasNoFormErrors();

    $storedContent = $page->translation->refresh()->content;
    $savedContent = is_string($storedContent)
        ? json_decode($storedContent, true, flags: JSON_THROW_ON_ERROR)
        : $storedContent;

    expect($savedContent)->toBeArray()
        ->and($savedContent[0]['type'])->toBe('content')
        ->and($savedContent[0]['data']['content'])->toBe($content)
        ->and($savedContent[0]['data']['mediaAlign'])->toBeNull()
        ->and($savedContent[0]['data']['mediaOrdering'])->toBeNull()
        ->and(Str::isUuid($savedContent[0]['data']['__capell']['instance_id']))->toBeTrue();
});

it('can save content blocks into string', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->create();
    $page = Page::factory()->recycle($language)->type($type)->create();

    $translation = Translation::factory()
        ->language($language)
        ->translatable($page)
        ->content(ContentStructure::Blocks)
        ->create();

    $content = ExtractContentFromBlocksAction::run(json_decode((string) $translation->content, true));

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->call('save')
        ->assertHasNoFormErrors();

    assertDatabaseHas(Translation::class, [
        'translatable_id' => $page->getKey(),
        'translatable_type' => $page->getMorphClass(),
        'language_id' => $language->getKey(),
        'content' => $content,
    ]);
});

it('can convert html content to blocks from the content editor hint action', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->withTranslations()->create();
    $translation = $page->translation;
    $content = $translation->content;

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->callFormComponentAction(
            sprintf('translations.record-%d.content', $translation->getKey()),
            'convertContentToBlocks',
        )
        ->assertNotified(__('capell-admin::message.content_structure_updated'));

    expect($page->refresh()->content_structure)->toBe(ContentStructure::Blocks);

    // The editor holds hydrated builder state (items keyed by uuid), as after a fresh mount.
    $blocks = data_get($component->instance()->data, sprintf('translations.record-%d.content', $translation->getKey()));
    $block = array_values($blocks)[0];
    expect(Str::isUuid((string) array_key_first($blocks)))->toBeTrue()
        ->and($blocks)->toHaveCount(1)
        ->and($block['type'])->toBe('content')
        ->and(trim(strip_tags(RichContentRenderer::make($block['data']['content'])->toHtml())))->toBe(trim(strip_tags((string) $content)));
});

it("offers block conversion only for a page, not for a package's page-like record", function (): void {
    $convert = collect(ContentEditor::make('content')->getHintActions())
        ->first(fn (Action $hint): bool => $hint->getName() === 'convertContentToBlocks');
    throw_unless($convert instanceof Action, RuntimeException::class, 'Expected the conversion action.');
    $editor = new EditPage;

    $page = Page::factory()->withTranslations()->create();
    data_set($editor, 'record', $page);
    expect($convert->livewire($editor)->isVisible())->toBeTrue();

    data_set($editor, 'record', FlatPage::query()->whereKey($page->getKey())->sole());
    expect($convert->isVisible())->toBeFalse();
});

it('content structure conversion action is only added to the main page content editor', function (): void {
    $contentEditor = ContentEditor::make('content');
    $heroEditor = ContentEditor::make('hero');

    expect(collect($contentEditor->getHintActions())->map->getName()->all())
        ->toContain('convertContentToBlocks')
        ->and(collect($heroEditor->getHintActions())->map->getName()->all())
        ->not->toContain('convertContentToBlocks')->not->toContain('convertContentToHtml');
});

it('default content block uses a simplified content-only schema', function (): void {
    $schema = Schema::make(Capell\Admin\Tests\Fixtures\Livewire::make())
        ->statePath('data')
        ->components([
            ContentBuilder::make('content'),
        ]);

    $builder = $schema->getComponents()[0];

    throw_unless($builder instanceof ContentBuilder, RuntimeException::class, 'Expected content builder.');

    $contentBlock = collect($builder->getBlocks())
        ->first(fn (object $block): bool => method_exists($block, 'getName') && $block->getName() === 'content');

    throw_unless($contentBlock instanceof Block, RuntimeException::class, 'Expected content block.');

    $childSchema = $contentBlock->getChildSchema();

    throw_unless($childSchema instanceof Schema, RuntimeException::class, 'Expected child schema.');

    $componentNames = collect($childSchema->getComponents())
        ->map(fn (object $component): ?string => method_exists($component, 'getName') ? $component->getName() : null)
        ->filter()
        ->values()
        ->all();

    // The content block keeps only its own fields; presentation-settings
    // wrappers (internal __capell* keys) are added to other blocks only.
    expect($componentNames)->toBe(['content', 'media', 'mediaAlign', 'mediaOrdering'])
        ->and(array_filter($componentNames, fn (string $name): bool => str_starts_with($name, '__capell')))->toBe([]);
});

it('can convert content blocks back to html from the More menu, not from a link on the content field', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create();

    $translation = Translation::factory()
        ->language($language)
        ->translatable($page)
        ->content(ContentStructure::Blocks)
        ->create();

    $content = ExtractContentFromBlocksAction::run(
        is_array($translation->content)
            ? $translation->content
            : (array) json_decode((string) $translation->content, true),
    );

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $header = collect($editor->instance()->getCachedHeaderActions());
    $builder = expectPresent($editor->instance()->form->getComponent(
        fn (mixed $component): bool => $component instanceof ContentBuilder,
    ));
    assert($builder instanceof ContentBuilder);

    expect(collect($builder->getHintActions())->map->getName()->all())->not->toContain('convertContentToHtml')
        ->and($header->reject(fn (object $action): bool => $action instanceof ActionGroup)->map->getName()->all())->not->toContain('convertContentToHtml')
        ->and($header->whereInstanceOf(ActionGroup::class)->flatMap(fn (ActionGroup $group): array => array_keys($group->getFlatActions()))->all())->toContain('convertContentToHtml');

    $component = $editor
        ->assertActionVisible('convertContentToHtml')
        ->callAction('convertContentToHtml')
        ->assertNotified(__('capell-admin::message.content_structure_updated'));

    expect($page->refresh()->content_structure)->toBe(ContentStructure::Html);

    // The rich editor holds its hydrated document, as after a fresh mount.
    $document = data_get($component->instance()->data, sprintf('translations.record-%d.content', $translation->getKey()));
    expect($document)->toBeArray()->toHaveKey('type', 'doc')
        ->and(trim(strip_tags(RichContentRenderer::make($document)->toHtml())))->toBe(trim(strip_tags($content)));
});

it('offers Edit as HTML only for a page built from blocks', function (): void {
    $page = Page::factory()
        ->type(Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create())
        ->withTranslations()
        ->create();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('convertContentToHtml');
});

it('can edit page type and handle updated the content data changing to builder', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations()->create();
    $content = $page->translation->content;

    $livewire = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ]);

    $livewire->assertSuccessful()
        ->call('save')
        ->assertHasNoFormErrors();

    $contentBuilder = $page->refresh();

    assertDatabaseHas(Translation::class, [
        'id' => $contentBuilder->translations->first()->getKey(),
        'language_id' => $language->getKey(),
        'content' => $content,
    ]);

    $livewire->mountAction(TestAction::make('editOption')->schemaComponent('blueprint_id', schema: 'form'))
        ->set('mountedActions.0.data.meta.content_structure', ContentStructure::Blocks->value)
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($page->blueprint->refresh())
        ->meta->content_structure->toBe(ContentStructure::Blocks->value);

    $livewire->call('save')
        ->assertHasNoFormErrors();

    $savedContent = Translation::query()
        ->findOrFail($contentBuilder->translations->first()->getKey())
        ->content;

    expect($savedContent)->toBeArray()
        ->and($savedContent[0]['type'])->toBe('content')
        ->and($savedContent[0]['data']['content'])->toBe($content)
        ->and($savedContent[0]['data']['mediaAlign'])->toBeNull()
        ->and($savedContent[0]['data']['mediaOrdering'])->toBeNull()
        ->and(Str::isUuid($savedContent[0]['data']['__capell']['instance_id']))->toBeTrue();
});

it('hydrates stored blocks when the content structure changes so fields are keyed and formatted like a fresh mount', function (): void {
    resolve(WidgetDiscovery::class)->register(FormattedFieldFilamentWidget::class);
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->create();
    $translation = Translation::factory()
        ->language($language)
        ->translatable($page)
        ->state(['content' => [['type' => FormattedFieldFilamentWidget::getWidgetName(), 'data' => ['reference' => FormattedFieldFilamentWidget::STORED]]]])
        ->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.' . $path, [])
        ->call('pageTypeContentStructureUpdated', ContentStructure::Blocks);

    $blocks = data_get($component->instance()->data, $path);

    expect($blocks)->toBeArray()->toHaveCount(1)
        ->and(array_keys($blocks)[0])->toBeString()
        ->and(Str::isUuid(array_keys($blocks)[0]))->toBeTrue()
        ->and(array_values($blocks)[0]['type'])->toBe(FormattedFieldFilamentWidget::getWidgetName())
        ->and(array_values($blocks)[0]['data']['reference'])->toBe(FormattedFieldFilamentWidget::FORMATTED);
});

it('keeps unsaved translation edits when the content structure changes', function (): void {
    resolve(WidgetDiscovery::class)->register(FormattedFieldFilamentWidget::class);
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create();
    $translation = Translation::factory()
        ->language($language)
        ->translatable($page)
        ->state([
            'title' => 'Stored title',
            'content' => [['type' => FormattedFieldFilamentWidget::getWidgetName(), 'data' => ['reference' => FormattedFieldFilamentWidget::STORED]]],
        ])
        ->create();
    $rowPath = sprintf('translations.record-%d', $translation->getKey());

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.' . $rowPath . '.title', 'Unsaved title')
        ->call('pageTypeContentStructureUpdated', ContentStructure::Blocks);

    $blocks = array_values(data_get($component->instance()->data, $rowPath . '.content'));

    expect(data_get($component->instance()->data, $rowPath . '.title'))->toBe('Unsaved title')
        ->and($translation->refresh()->title)->toBe('Stored title')
        ->and($blocks)->toHaveCount(1)
        ->and($blocks[0]['data']['reference'])->toBe(FormattedFieldFilamentWidget::FORMATTED);
});

it('keeps blocks already in the editor as blocks when the content structure is confirmed', function (): void {
    resolve(WidgetDiscovery::class)->register(FormattedFieldFilamentWidget::class);
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create();
    $translation = Translation::factory()
        ->language($language)
        ->translatable($page)
        ->state(['content' => [['type' => FormattedFieldFilamentWidget::getWidgetName(), 'data' => ['reference' => FormattedFieldFilamentWidget::STORED]]]])
        ->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->call('pageTypeContentStructureUpdated', ContentStructure::Blocks);

    $blocks = array_values(data_get($component->instance()->data, $path));

    expect($blocks)->toHaveCount(1)
        ->and($blocks[0]['type'])->toBe(FormattedFieldFilamentWidget::getWidgetName())
        ->and($blocks[0]['data']['reference'])->toBe(FormattedFieldFilamentWidget::FORMATTED);
});

it('warns editors when the page type content structure changes', function (): void {
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->type($type)->create();

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->call('pageTypeContentStructureUpdated', ContentStructure::Blocks)
        ->assertNotified(__('capell-admin::message.content_structure_updated'));

    expect($component->instance()->record->refresh()->content_structure)
        ->toBe(ContentStructure::Blocks);
});

it('does not persist a content structure change for a locked-out editor', function (): void {
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->type($type)->create();
    $owner = test()->createUser(['name' => 'Ben']);
    $otherEditor = test()->createUserWithRole('super_admin', ['name' => 'Other Editor']);

    ContentLock::query()->create([
        'user_id' => $owner->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => Date::now()->addMinutes(15),
    ]);

    test()->actingAs($otherEditor);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->call('pageTypeContentStructureUpdated', ContentStructure::Blocks)
        ->assertNotified(__('capell-admin::message.content_lock_not_saved', ['name' => 'Ben']));

    expect($page->refresh()->content_structure_override)->toBeNull()
        ->and($page->content_structure)->toBe(ContentStructure::Html);
});

it('adds a view-page notification action for the current page URL', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    $page = Page::factory()
        ->site($site)
        ->withTranslations()
        ->createOne();

    $urls = createPageUrlHistory($page, '/notification-test', '/superseded-notification-test');

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->instance();

    throw_unless($component instanceof EditPage, RuntimeException::class, 'Expected EditPage Livewire component instance.');

    arrangePageUrlHistory($component, $urls['canonical'], $urls['redirect']);

    $method = new ReflectionMethod(EditPage::class, 'getSavedNotification');
    $notification = $method->invoke($component);

    throw_unless($notification instanceof Notification, RuntimeException::class, 'Expected a saved notification from EditPage.');

    $viewAction = collect($notification->getActions())
        ->first(fn (mixed $action): bool => $action instanceof Action && $action->getName() === 'view-page');

    expect($viewAction)->toBeInstanceOf(Action::class);

    throw_unless($viewAction instanceof Action, RuntimeException::class, 'Expected a view-page notification action from EditPage.');

    expect($viewAction->getUrl())->toBe(PageUrlPresenter::fullUrl($urls['canonical']))
        ->not->toBe(PageUrlPresenter::fullUrl($urls['redirect']))
        ->and($viewAction->shouldOpenUrlInNewTab())->toBeTrue();
});

it('hydrates a restored scratch draft held in another schema shape so blocks are keyed and formatted like a fresh mount', function (): void {
    resolve(WidgetDiscovery::class)->register(FormattedFieldFilamentWidget::class);
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create();
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => []])->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    // A draft saved before the schema changed holds the stored, list-keyed shape.
    $payload = $component->instance()->data;
    data_set($payload, $path, [['type' => FormattedFieldFilamentWidget::getWidgetName(), 'data' => ['reference' => FormattedFieldFilamentWidget::STORED]]]);

    $component->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: $payload)
        ->assertNotified(__('capell-admin::scratch_drafts.restored'));

    $blocks = data_get($component->instance()->data, $path);

    expect($blocks)->toBeArray()->toHaveCount(1)
        ->and(Str::isUuid((string) array_key_first($blocks)))->toBeTrue()
        ->and(array_values($blocks)[0]['type'])->toBe(FormattedFieldFilamentWidget::getWidgetName())
        ->and(array_values($blocks)[0]['data']['reference'])->toBe(FormattedFieldFilamentWidget::FORMATTED);
});

it('restores a scratch draft of the current schema without changing the edited values', function (): void {
    resolve(WidgetDiscovery::class)->register(FormattedFieldFilamentWidget::class);
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['name' => 'Saved name']);
    $translation = Translation::factory()
        ->language($language)
        ->translatable($page)
        ->state(['content' => [['type' => FormattedFieldFilamentWidget::getWidgetName(), 'data' => ['reference' => FormattedFieldFilamentWidget::STORED]]]])
        ->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Draft name');
    $payload = $component->instance()->data;
    $component->set('data.name', 'Unrelated edit');

    $component->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: $payload);

    $blocks = array_values(data_get($component->instance()->data, $path));

    expect($component->instance()->data['name'])->toBe('Draft name')
        ->and($blocks)->toHaveCount(1)
        ->and($blocks[0]['data']['reference'])->toBe(FormattedFieldFilamentWidget::FORMATTED);
});

it('restores a scratch draft saved as HTML into a page that now uses blocks', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create();
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => []])->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $payload = $component->instance()->data;
    data_set($payload, $path, '<p>Recovered edit</p>');

    $component->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: $payload)
        ->assertNotified(__('capell-admin::scratch_drafts.restored'));

    $blocks = array_values(data_get($component->instance()->data, $path));

    expect($blocks)->toHaveCount(1)
        ->and($blocks[0]['type'])->toBe('content')
        ->and(json_encode($blocks[0]['data']))->toContain('Recovered edit');
});

it('keeps the text of a rich editor document in a restored scratch draft', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->create();
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => '<p>Saved</p>'])->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $payload = $component->instance()->data;
    data_set($payload, $path, ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Recovered edit']]]]]);

    $component->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: $payload)
        ->assertNotified(__('capell-admin::scratch_drafts.restored'));

    expect(json_encode(data_get($component->instance()->data, $path)))->toContain('Recovered edit');
});

it('restores a rich editor document draft into a page that now uses blocks', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create();
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => []])->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $payload = $component->instance()->data;
    data_set($payload, $path, ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Recovered edit']]]]]);

    $component->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: $payload)
        ->assertNotified(__('capell-admin::scratch_drafts.restored'));

    $blocks = array_values(data_get($component->instance()->data, $path));

    expect($blocks)->toHaveCount(1)
        ->and(json_encode($blocks[0]['data']))->toContain('Recovered edit');
});

it('refuses a scratch draft whose blocks an HTML editor cannot hold and leaves the form unchanged', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['name' => 'Saved name']);
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => '<p>Saved</p>'])->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $before = $component->instance()->data;
    $payload = $before;
    $payload['name'] = 'Draft name';
    data_set($payload, $path, [['type' => 'cards', 'data' => ['title' => 'Recovered card']]]);

    $component->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: $payload)
        ->assertNotified(__('capell-admin::scratch_drafts.restore_incompatible'));

    expect($component->instance()->data['name'])->toBe('Saved name')
        ->and(data_get($component->instance()->data, $path))->toBe(data_get($before, $path));
});

it('opens the History drawer from ?action=versionHistory on the edit page', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $page->load(['translations', 'pageUrls']);
    $page->save();

    // The link the Demo and other outside pages follow; it must load, not error.
    get(PageResource::getUrl('edit', ['record' => $page]) . '?action=' . EditPage::VERSION_HISTORY_ACTION)
        ->assertSuccessful();

    Livewire::withQueryParams(['action' => EditPage::VERSION_HISTORY_ACTION])
        ->test(EditPage::class, ['record' => $page->getRouteKey()])
        ->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', EditPage::VERSION_HISTORY_ACTION)
        ->assertSeeLivewire(EventSourcedHistoryRelationManager::class);
});

it('opens the History drawer when the publish panel asks for it', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionNotMounted(EditPage::VERSION_HISTORY_ACTION)
        ->dispatch('open-version-history')
        ->assertActionMounted(EditPage::VERSION_HISTORY_ACTION)
        ->assertSee(__('capell-admin::event-sourcing.version_history'))
        ->assertSeeLivewire(EventSourcedHistoryRelationManager::class);
});

/** Renders the page editor's History drawer content, children included. */
function historyDrawerHtml(Page $page): string
{
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->instance();
    assert($component instanceof EditPage);

    $content = $component->getAction(EditPage::VERSION_HISTORY_ACTION)?->getModalContent();
    throw_unless($content instanceof View, RuntimeException::class, 'Expected the History drawer content view.');

    return $content->render();
}

function livewireNameMarker(string $class): string
{
    return trim(htmlspecialchars(json_encode(['name' => resolve('livewire.factory')->resolveComponentName($class)], JSON_THROW_ON_ERROR)), '{}');
}

it('lists the page activity in the History drawer, below its versions', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    activity()
        ->performedOn($page)
        ->event('updated')
        ->log('History drawer activity line');

    $html = historyDrawerHtml($page);
    $versionsAt = strpos($html, livewireNameMarker(EventSourcedHistoryRelationManager::class));
    $activityAt = strpos($html, livewireNameMarker(ActivityHistoryRelationManager::class));

    expect($versionsAt)->toBeInt()
        ->and($activityAt)->toBeInt()
        ->and((int) $versionsAt)->toBeLessThan((int) $activityAt)
        ->and($html)->toContain('History drawer activity line');
});

it("shows a site editor with the activity permission this page's activity and nothing from another site", function (): void {
    foreach (['View:Page', 'Update:Page', 'ViewAny:Activity'] as $permission) {
        Permission::findOrCreate($permission);
    }

    $page = Page::factory()->withTranslations()->createOne();
    $otherSitePage = Page::factory()->withTranslations()->createOne();

    expect($otherSitePage->site_id)->not->toBe($page->site_id);

    activity()->performedOn($page)->event('updated')->log('Activity on this site');
    activity()->performedOn($otherSitePage)->event('updated')->log('Activity on another site');

    $user = test()->createUserWithPermission(['View:Page', 'Update:Page', 'ViewAny:Activity']);
    $user->assignedSiteIds = collect([$page->site_id]);

    test()->actingAs($user);

    expect(historyDrawerHtml($page))->toContain(livewireNameMarker(ActivityHistoryRelationManager::class))
        ->toContain('Activity on this site')
        ->not->toContain('Activity on another site');

    // The drawer's list is scoped to the editor's sites, not only to its own page.
    Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $otherSitePage, 'pageClass' => EditPage::class, 'inEditorDrawer' => true])
        ->assertSuccessful()
        ->assertCountTableRecords(0);
});

it('leaves activity out of the History drawer for an editor who cannot view activity', function (): void {
    foreach (['View:Page', 'Update:Page'] as $permission) {
        Permission::findOrCreate($permission);
    }

    $page = Page::factory()->withTranslations()->createOne();
    $user = test()->createUserWithPermission(['View:Page', 'Update:Page']);
    $user->assignedSiteIds = collect([$page->site_id]);

    test()->actingAs($user);

    expect(historyDrawerHtml($page))->toContain(livewireNameMarker(EventSourcedHistoryRelationManager::class))
        ->not->toContain(livewireNameMarker(ActivityHistoryRelationManager::class));
});

it('shows the accessible page address and groups secondary actions under More', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $livewire = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeHtml('<span class="sr-only">' . e(__('capell-admin::form.page_address')) . '</span>')
        ->assertSee(__('capell-admin::button.more'));

    $component = $livewire->instance();
    assert($component instanceof EditPage);

    $groups = collect($component->getCachedHeaderActions())
        ->filter(fn (object $action): bool => $action instanceof ActionGroup);
    $moreGroups = $groups->filter(fn (ActionGroup $group): bool => $group->getLabel() === __('capell-admin::button.more'));
    expect($groups->filter(fn (ActionGroup $group): bool => $group->getLabel() === __('capell-admin::button.advanced')))->toBeEmpty();

    expect($moreGroups)->toHaveCount(1)
        ->and($groups->contains(fn (ActionGroup $group): bool => $group->getLabel() === __('capell-admin::button.view_page')))->toBeFalse();

    $more = $moreGroups->first();
    assert($more instanceof ActionGroup);

    $actions = $more->getFlatActions();
    expect($actions['delete'] ?? null)->toBeInstanceOf(DeleteAction::class);
    foreach ([
        'frontendSourceMap' => ['capell-admin::generic.frontend_source_map', 'capell-admin::generic.frontend_source_map_description'],
        'frontendResourceDiagnostics' => ['capell-admin::generic.frontend_resource_diagnostics', 'capell-admin::generic.frontend_resource_diagnostics_description'],
    ] as $name => [$label, $description]) {
        $action = $actions[$name] ?? null;
        expect($action)->toBeInstanceOf(Action::class);
        assert($action instanceof Action);

        expect($action->getLabel())->toBe(__($label))
            ->and($action->getTooltip())->toBe(__($description))
            ->and($action->getModalDescription())->toBe(__($description));
    }
});

it('marks the page editor so its phone layout pins Save and the other header actions to the bottom', function (): void {
    $page = Page::factory()->createOne();

    $html = get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertSuccessful()
        ->getContent();

    expect(preg_match('/<div[^>]*class="[^"]*\bfi-page\b[^"]*\bcapell-page-editor\b/', (string) $html))->toBe(1);
});
