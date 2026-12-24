<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Contracts\Extenders\PagePreviewActionExtender;
use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\RollbackDirection;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\ResultsPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Tests\Fixtures\EditPageWithAppendedHeaderAction;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeKind;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeStrength;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    // The Frontend package draws the previews.
    app()->instance(ThemePreviewRendererInterface::class, Mockery::mock(ThemePreviewRendererInterface::class));
});

/**
 * @param  list<Action>  $actions
 */
function contributeEditPageHeaderActions(array $actions): void
{
    app()->instance('tests.editor-header-extender', new readonly class($actions) implements ResourceHeaderActionExtender
    {
        /** @param list<Action> $actions */
        public function __construct(private array $actions) {}

        public function supports(string $pageClass): bool
        {
            return is_a($pageClass, EditPage::class, true);
        }

        /** @return list<Action> */
        public function actions(): array
        {
            return $this->actions;
        }
    });
    app()->tag(['tests.editor-header-extender'], ResourceHeaderActionExtender::TAG);
}

/**
 * A header entry's name: the action's name, "publish-menu" for the Publish
 * button's menu, or "more" for the More menu.
 */
function headerEntryName(Action|ActionGroup $action): string
{
    if (! $action instanceof ActionGroup) {
        return (string) $action->getName();
    }

    return ($action->getExtraAttributes()['data-publish-menu'] ?? false) === true ? 'publish-menu' : 'more';
}

/**
 * @return list<string>
 */
function publishMenuNames(EditPage $component): array
{
    $menu = collect($component->getCachedHeaderActions())->first(fn (object $action): bool => $action instanceof ActionGroup && headerEntryName($action) === 'publish-menu');

    return $menu instanceof ActionGroup ? array_keys(array_filter($menu->getFlatActions(), fn (Action $action): bool => $action->isVisible())) : [];
}

/**
 * Top-level header entries in order: action names, with "more" for the More menu.
 *
 * @return list<string>
 */
function topLevelHeaderNames(EditPage $component): array
{
    return array_values(array_map(
        headerEntryName(...),
        $component->getCachedHeaderActions(),
    ));
}

/**
 * @return list<string>
 */
function visibleTopLevelHeaderNames(EditPage $component): array
{
    return array_values(array_map(
        headerEntryName(...),
        array_filter($component->getCachedHeaderActions(), static fn (Action|ActionGroup $action): bool => $action->isVisible()),
    ));
}

/**
 * @return list<string>
 */
function moreMenuNames(EditPage $component): array
{
    $more = collect($component->getCachedHeaderActions())->first(fn (object $action): bool => $action instanceof ActionGroup && headerEntryName($action) === 'more');

    return $more instanceof ActionGroup ? array_keys($more->getFlatActions()) : [];
}

/**
 * @return list<string>
 */
function colouredHeaderButtons(EditPage $component): array
{
    return array_values(array_map(
        static fn (Action $action): string => (string) $action->getName(),
        array_filter(
            $component->getCachedHeaderActions(),
            static fn (Action|ActionGroup $action): bool => $action instanceof Action && $action->isVisible() && $action->getColor() !== 'gray',
        ),
    ));
}

function headerPagePermission(string $affix): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(
        affix: $affix,
        separator: $permissions->separator,
        subject: 'Page',
        case: $permissions->case,
    );
}

function unpublishedPage(): Page
{
    return Page::factory()->withTranslations()->createOne(['visible_from' => now()->addCentury(), 'visible_until' => null]);
}

function editorFor(Page $page, string $class = EditPage::class): EditPage
{
    $component = Livewire::test($class, ['record' => $page->getRouteKey()])->assertSuccessful()->instance();

    assert($component instanceof EditPage);

    return $component;
}

it('lays out an unpublished page header as Publish and its menu, Preview and More with one coloured button', function (): void {
    test()->actingAsAdmin();

    $component = editorFor(unpublishedPage());

    expect(visibleTopLevelHeaderNames($component))->toBe(['save', 'publish-menu', 'previewDraftPage', 'more'])
        ->and(publishMenuNames($component))->toBe(['saveDraft', 'schedulePublish'])
        ->and(colouredHeaderButtons($component))->toBe(['save'])
        ->and(moreMenuNames($component))->toContain('create', 'replicate', EditPage::VERSION_HISTORY_ACTION, 'delete');
});

it('lays out a live page header with Publish and its menu first, then Preview, More last and no Save version', function (): void {
    test()->actingAsAdmin();

    $component = editorFor(Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]));

    expect(visibleTopLevelHeaderNames($component))->toBe(['save', 'publish-menu', 'previewDraftPage', 'more'])
        ->and(publishMenuNames($component))->toBe(['scheduleUnpublish', 'unpublishPage'])
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('publishes the page with its changes from the Publish button', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Published from the header'])
        ->callAction('save')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.published_notification'))
        ->assertDispatched('page-publish-state-changed', pageId: (int) $page->getKey())
        ->assertActionHasLabel('save', __('capell-admin::button.publish'));

    $page->refresh();

    expect($page->name)->toBe('Published from the header')
        ->and($page->isPending())->toBeFalse();
});

it('saves a draft from Save draft without publishing the page', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Still a draft'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    $page->refresh();

    expect($page->name)->toBe('Still a draft')
        ->and($page->isPending())->toBeTrue();
});

it('does not publish when the form fails validation', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $translationKey = array_key_first((array) $editor->get('data.translations'));

    $editor->set(sprintf('data.translations.%s.title', $translationKey), '')
        ->callAction('save')
        ->assertHasErrors()
        ->assertNotNotified(__('capell-admin::message.published_notification'));

    expect($page->refresh()->isPending())->toBeTrue();
});

it('does not publish while another editor holds the content lock', function (): void {
    $page = unpublishedPage();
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

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('save')
        ->assertNotNotified(__('capell-admin::message.published_notification'));

    expect($page->refresh()->isPending())->toBeTrue();

    Date::setTestNow();
});

it('asks for the impact confirmation before publishing a page other content depends on', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();
    $linkingPage = Page::factory()->withTranslations()->createOne(['name' => 'Linking page']);
    ContentGraphEdge::query()->create([
        'source_type' => Page::class,
        'source_id' => $linkingPage->id,
        'target_type' => Page::class,
        'target_id' => $page->id,
        'kind' => ContentGraphEdgeKind::LinksToPage,
        'strength' => ContentGraphEdgeStrength::Weak,
        'source_package' => 'capell-app/core',
    ]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction('save')
        ->assertActionMounted('save')
        ->call('forceRender')
        ->assertSee(__('capell-admin::impact.heading'))
        ->assertSee('Linking page');

    expect($page->refresh()->isPending())->toBeTrue();

    $editor->callMountedAction()->assertHasNoFormErrors();

    expect($page->refresh()->isPending())->toBeFalse();
});

it('puts Send for review in place of Publish for someone who cannot publish', function (): void {
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = collect(['view_any', 'view', 'update'])
        ->map(fn (string $affix): string => headerPagePermission($affix))
        ->all();

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $page = unpublishedPage();
    $editor = test()->createUserWithPermission($permissions);
    $editor->assignedSiteIds = collect([(int) $page->site_id]);

    test()->actingAs($editor);

    contributeEditPageHeaderActions([Action::make('submitPageForReview')->label('Submit for review')]);

    $component = editorFor($page);

    expect(visibleTopLevelHeaderNames($component))->toContain('submitPageForReview')
        ->not->toContain('save')
        ->and(moreMenuNames($component))->not->toContain('submitPageForReview')
        ->and(colouredHeaderButtons($component))->toBe(['submitPageForReview'])
        ->and($component->getAction('submitPageForReview')?->getLabel())->toBe(__('capell-admin::button.send_for_review'));
});

it('keeps Submit for review under More for someone who can publish', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([Action::make('submitPageForReview')->label('Submit for review')]);

    $component = editorFor(unpublishedPage());

    expect(moreMenuNames($component))->toContain('submitPageForReview')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('keeps the AI Assistant in the header in grey and moves every other contributed action under More', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([
        Action::make('ai-assistant')->label('AI Assistant')->color('primary'),
        Action::make('packageExtra')->label('Package extra')->color('primary'),
    ]);

    $component = editorFor(unpublishedPage());

    $topLevel = topLevelHeaderNames($component);

    expect($topLevel)->toContain('ai-assistant')
        ->not->toContain('packageExtra')
        ->and(array_slice($topLevel, 0, (int) array_search('more', $topLevel, true)))->toContain('ai-assistant')
        ->and(moreMenuNames($component))->toContain('packageExtra')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('keeps the Visual editor as a header button beside the AI Assistant, outside the More menu', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([Action::make('openVisualEditor')->label('Visual editor')]);

    $component = editorFor(unpublishedPage());

    $topLevel = topLevelHeaderNames($component);

    expect($topLevel)->toContain('openVisualEditor')
        ->and(array_slice($topLevel, 0, (int) array_search('more', $topLevel, true)))->toContain('openVisualEditor')
        ->and(moreMenuNames($component))->not->toContain('openVisualEditor');
});

it('moves a header action a subclass appends under More', function (): void {
    test()->actingAsAdmin();

    $component = editorFor(unpublishedPage(), EditPageWithAppendedHeaderAction::class);

    expect(topLevelHeaderNames($component))->not->toContain('appendedBySubclass')
        ->and(moreMenuNames($component))->toContain('appendedBySubclass')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('offers Add sub-page under More, starting the new page under the current one', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHasLabel('create', __('capell-admin::button.add_sub_page'))
        ->mountAction('create')
        ->assertActionMounted('create')
        ->assertSet('mountedActions.0.data.parent_id', $page->getKey());
});

it('manages web addresses in a Web address section of the SEO settings tab', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSee(__('capell-admin::tab.seo_settings'))
        ->assertSee(__('capell-admin::form.web_address'))
        ->assertSeeLivewire(UrlsRelationManager::class);
});

it('keeps web address management on every registered page type', function (): void {
    test()->actingAsAdmin();
    $configurators = AdminSurfaceLookup::configurators(ConfiguratorTypeEnum::Page);
    $missing = [];

    expect(array_values($configurators))->toContain(DefaultPageConfigurator::class, LandingPageConfigurator::class, ResultsPageConfigurator::class);

    foreach ($configurators as $key => $configurator) {
        $blueprint = Blueprint::factory()->page()->createOne(['admin' => ['configurator' => $key]]);
        $page = Page::factory()->type($blueprint)->withTranslations()->createOne();
        $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful();

        $hasSection = str_contains($component->html(), (string) __('capell-admin::form.web_address'));
        $hasUrlsTab = in_array(UrlsRelationManager::class, $component->instance()->getRelationManagers(), true);

        if (! $hasSection && ! $hasUrlsTab) {
            $missing[] = $configurator;
        }
    }

    expect($missing)->toBe([]);
});

it('binds Cmd/Ctrl+S only to the button that saves without publishing', function (): void {
    test()->actingAsAdmin();

    $draft = editorFor(unpublishedPage());
    $live = editorFor(Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]));
    $scheduled = editorFor(Page::factory()->withTranslations()->createOne(['visible_from' => now()->addWeek(), 'visible_until' => null]));
    $offSite = editorFor(Page::factory()->withTranslations()->createOne(['visible_from' => now()->subWeek(), 'visible_until' => now()->subDay()]));

    expect($draft->getAction('save')?->getKeyBindings())->toBeNull()
        ->and($draft->getAction('saveDraft')?->getKeyBindings())->toBe(['mod+s'])
        ->and($live->getAction('save')?->getKeyBindings())->toBe(['mod+s'])
        ->and($scheduled->getAction('save')?->getKeyBindings())->toBe(['mod+s'])
        ->and($offSite->getAction('save')?->getKeyBindings())->toBeNull()
        ->and($offSite->getAction('saveDraft')?->getKeyBindings())->toBe(['mod+s']);
});

it('never binds Cmd/Ctrl+S to a contributed Publish or Submit for review', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([
        Action::make('publish')->keyBindings(['mod+s']),
        Action::make('submitPageForReview'),
    ]);

    $component = editorFor(unpublishedPage());

    expect($component->getAction('publish')?->getKeyBindings())->toBeNull()
        ->and($component->getAction('submitPageForReview')?->getKeyBindings())->toBeNull()
        ->and($component->getAction('saveDraft')?->getKeyBindings())->toBe(['mod+s']);
});

it('saves the form before a contributed Publish runs, and runs nothing when the save fails', function (string $name): void {
    test()->actingAsAdmin();
    $ran = new ArrayObject;
    contributeEditPageHeaderActions([
        Action::make($name)->action(function () use ($ran): void {
            $ran->append(true);
        }),
    ]);
    $page = unpublishedPage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Saved before the action'])
        ->callAction($name)
        ->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Saved before the action')
        ->and(count($ran))->toBe(1);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => ''])
        ->callAction($name)
        ->assertHasFormErrors(['name']);

    expect($page->refresh()->name)->toBe('Saved before the action')
        ->and(count($ran))->toBe(1);
})->with(['publish', 'submitPageForReview']);

it('reloads the editor after a version is restored from the drawer', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();
    $other = unpublishedPage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->dispatch('page-version-restored', pageId: (int) $other->getKey())
        ->assertNoRedirect()
        ->dispatch('page-version-restored', pageId: (int) $page->getKey())
        ->assertRedirect(PageResource::getUrl('edit', ['record' => $page]));
});

it('says a version was restored on the page that reloads', function (RollbackDirection $direction, string $message): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();
    $other = unpublishedPage();

    // A message sent before this request belongs to the page being left, so the
    // reload would take it away before anyone could read it.
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->dispatch('page-version-restored', pageId: (int) $other->getKey(), direction: $direction->value)
        ->assertNotNotified(__($message))
        ->dispatch('page-version-restored', pageId: (int) $page->getKey(), direction: $direction->value)
        ->assertNotified(__($message));
})->with([
    'back' => [RollbackDirection::Back, 'capell-admin::event-sourcing.rollback_done'],
    'forward' => [RollbackDirection::Forward, 'capell-admin::event-sourcing.roll_forward_done'],
]);

it('keeps one Preview in the header, preferring a package live preview, and puts the other under More', function (): void {
    test()->actingAsAdmin();
    app()->instance('tests.preview-extender', new readonly class implements PagePreviewActionExtender
    {
        /** @return list<Action> */
        public function actions(): array
        {
            return [Action::make('peekPagePreview')->label('Preview changes')];
        }
    });
    app()->tag(['tests.preview-extender'], PagePreviewActionExtender::TAG);

    $component = editorFor(unpublishedPage());

    expect(visibleTopLevelHeaderNames($component))->toBe(['save', 'publish-menu', 'peekPagePreview', 'more'])
        ->and(moreMenuNames($component))->toContain('previewDraftPage');
});
