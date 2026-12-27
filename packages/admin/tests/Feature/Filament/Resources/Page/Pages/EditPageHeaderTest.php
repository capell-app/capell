<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\Admin\Contracts\Extenders\PagePreviewActionExtender;
use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\RollbackDirection;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\ResultsPageConfigurator;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Tests\Fixtures\EditPageWithAppendedHeaderAction;
use Capell\Admin\Tests\Fixtures\Widgets\PassingNoticeWidget;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeKind;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeStrength;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\Element;
use Dom\HTMLDocument;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Illuminate\Foundation\Auth\User;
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
        ->and(moreMenuNames($component))->toContain('replicate', 'delete');
});

it('holds each button that saves or publishes while a file is still uploading', function (): void {
    // Bug caught: a page published during an upload lost its photo, because Filament holds only a button inside the form.
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([Action::make('submitPageForReview'), Action::make('somethingElse')]);

    $component = editorFor(unpublishedPage());
    $held = collect($component->getCachedHeaderActions())
        ->flatMap(static fn (Action|ActionGroup $action): array => $action instanceof ActionGroup ? $action->getFlatActions() : [$action])
        ->filter(static fn (Action $action): bool => ($action->getExtraAttributes()['data-capell-waits-for-uploads'] ?? null) === __('capell-admin::message.wait_for_upload')
            && $action->getExtraAttributes()['data-capell-upload-failed'] === __('capell-admin::message.upload_failed'))
        ->map(static fn (Action $action): string => (string) $action->getName());

    expect($held)->toContain('save', 'saveDraft', 'schedulePublish', 'sendForReview', 'submitPageForReview')
        ->not->toContain('previewDraftPage')
        ->not->toContain('somethingElse');
});

it('keeps the place of the notices above the form when the last one goes', function (): void {
    // Bug caught: publishing took the notice about the stored copy away. Livewire then took the form for the notices and
    // built the form and the tables again: each column stood in the column menu twice, and the browser logged errors.
    test()->actingAsAdmin();
    $extender = Mockery::mock(PageEditExtender::class)->shouldIgnoreMissing([]);
    $extender->shouldReceive('getHeaderWidgets')->andReturn([PassingNoticeWidget::class]);
    app()->instance('tests.passing-notice-extender', $extender);
    app()->tag(['tests.passing-notice-extender'], PageEditExtender::TAG);

    PassingNoticeWidget::$shows = true;

    $component = Livewire::test(EditPage::class, ['record' => unpublishedPage()->getRouteKey()]);
    $parts = static fn (): array => array_map(
        static fn (Element $part): bool => $part->hasAttribute('hidden'),
        iterator_to_array(HTMLDocument::createFromString($component->html(), LIBXML_NOERROR)->querySelectorAll('.fi-page-content > *')),
    );
    $withNotice = $parts();

    PassingNoticeWidget::$shows = false;
    $component->call('$refresh');
    $withoutNotice = $parts();

    // The place that is empty now takes no room above the form.
    expect($withNotice)->not->toContain(true)
        ->and($withoutNotice)->toHaveCount(count($withNotice))
        ->and(array_filter($withoutNotice))->toHaveCount(1);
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

it('moves every contributed action under More, the AI Assistant as well', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([
        Action::make('ai-assistant')->label('AI Assistant')->color('primary'),
        Action::make('packageExtra')->label('Package extra')->color('primary'),
    ]);

    $component = editorFor(unpublishedPage());

    expect(topLevelHeaderNames($component))->toBe(['save', 'publish-menu', 'previewDraftPage', 'more'])
        ->and(moreMenuNames($component))->toContain('ai-assistant', 'packageExtra')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('moves a header action a subclass appends under More', function (): void {
    test()->actingAsAdmin();

    $component = editorFor(unpublishedPage(), EditPageWithAppendedHeaderAction::class);

    expect(topLevelHeaderNames($component))->not->toContain('appendedBySubclass')
        ->and(moreMenuNames($component))->toContain('appendedBySubclass')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('keeps Add sub-page out of More, ready for the list of children to open it under this page', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();

    expect(moreMenuNames(editorFor($page)))->not->toContain('create');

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

it('keeps one Preview on the screen, preferring a package live preview', function (): void {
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
        ->and(moreMenuNames($component))->not->toContain('previewDraftPage')->not->toContain('peekPagePreview');
});

/** Somebody who may edit this page and not publish it. */
function pageAuthor(Page $page): User
{
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = array_map(headerPagePermission(...), ['view_any', 'view', 'update']);
    array_map(static fn (string $permission): Spatie\Permission\Contracts\Permission => Permission::findOrCreate($permission), $permissions);
    $author = test()->createUserWithPermission($permissions);
    $author->assignedSiteIds = collect([(int) $page->site_id]);

    return $author;
}

/** What stands between the breadcrumbs and the first field, as the browser gets it. */
function pageTop(Page $page): Element
{
    Filament::bootCurrentPanel();
    $html = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful()->html();
    $header = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('.fi-header');
    assert($header instanceof Element);

    return $header;
}

/** The badge a page has before anything is typed in it. */
function pageBadge(Page $page): string
{
    return trim((string) pageTop($page)->querySelector('[data-page-editor-saved-status]')?->textContent);
}

function editorSentForReview(Page $page): EditPage
{
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('sendForReview')->instance();
    assert($editor instanceof EditPage);

    return $editor;
}

dataset('page states', [
    'draft' => ['draft', 'Draft'],
    'scheduled' => ['scheduled', 'Scheduled for 14 Mar 2031, 09:30'],
    'published' => ['published', 'Published'],
    'unpublished' => ['unpublished', 'Unpublished'],
    'binned' => ['binned', 'In the bin'],
]);

function pageInState(string $state): Page
{
    $page = Page::factory()->withTranslations()->createOne(match ($state) {
        'draft' => ['visible_from' => PublishSentinel::draftValue(), 'visible_until' => null],
        'scheduled' => ['visible_from' => '2031-03-14 09:30:00', 'visible_until' => null],
        'unpublished' => ['visible_from' => now()->subMonth(), 'visible_until' => now()->subDay()],
        default => ['visible_from' => now()->subDay(), 'visible_until' => null],
    });

    if ($state === 'binned') {
        $page->delete();
    }

    return $page;
}

it('never shows more than four controls, however many a package adds and whoever is looking', function (string $state, string $badge): void {
    $page = pageInState($state);
    contributeEditPageHeaderActions([
        Action::make('ai-assistant')->label('AI Assistant')->button()->color('primary'),
        Action::make('openVisualEditor')->label('Visual editor'),
        Action::make('submitPageForReview')->label('Submit for review'),
        ...array_map(static fn (int $number): Action => Action::make('extra' . $number)->label('Extra ' . $number)->color('primary'), range(1, 6)),
    ]);

    foreach ([test()->createUserWithRole('super_admin'), pageAuthor($page)] as $person) {
        test()->actingAs($person);
        $names = visibleTopLevelHeaderNames(editorFor($page));

        // Publish and the arrow beside it are one control: the arrow never stands alone.
        expect(count(array_diff($names, ['publish-menu'])))->toBeLessThanOrEqual(4)
            ->and(end($names))->toBe('more')
            ->and(in_array('publish-menu', $names, true) && ! in_array($names[0], ['save', 'submitPageForReview', 'sendForReview'], true))->toBeFalse();
    }
})->with('page states');

it('says where the page stands in one badge beside its name, and nothing else', function (string $state, string $badge): void {
    test()->actingAsAdmin();
    $page = pageInState($state);
    $top = pageTop($page);

    expect(pageBadge($page))->toBe($badge)
        ->and($top->querySelectorAll('.capell-record-badge')->length)->toBe(1)
        ->and($top->querySelector('.fi-header-actions-ctn .capell-record-badge'))->toBeNull();
})->with('page states');

it('says Unpublished changes for a draft of a page visitors see, and Draft for a page that is one', function (string $state, string $badge): void {
    test()->actingAsAdmin();

    expect(trim((string) pageTop(pageInState($state))->querySelector('[data-page-editor-draft-status]')?->textContent))->toBe($badge);
})->with([
    'published' => ['published', 'Unpublished changes'],
    'scheduled' => ['scheduled', 'Unpublished changes'],
    'draft' => ['draft', 'Draft'],
]);

it('shows the address once, under the title', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations(slug: 'only-once')->createOne(['visible_from' => now()->subDay()]);
    $top = pageTop($page);

    expect((string) $top->textContent)->not->toContain('only-once')
        ->and($top->querySelector('.fi-header-subheading'))->toBeNull()
        ->and($top->querySelectorAll('a[href*="only-once"]')->length)->toBe(0);
});

it('says under the title how many more addresses there are, and opens them', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay()]);
    $links = static fn (): array => iterator_to_array(HTMLDocument::createFromString(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html(), LIBXML_NOERROR)->querySelectorAll('[data-other-addresses]'));
    $urls = $page->pageUrls()->count();

    expect($urls)->toBe(1)->and($links())->toBe([]);

    $address = $page->pageUrls()->sole();
    foreach (['/older', '/oldest'] as $url) {
        $address->replicate()->forceFill(['url' => $url, 'type' => 'redirect'])->save();
    }

    [$link] = $links();
    parse_str((string) parse_url((string) $link->getAttribute('href'), PHP_URL_QUERY), $query);

    expect(trim((string) $link->textContent))->toBe('2 more addresses')
        ->and(data_get($query, 'filters.pageable.pageable_id'))->toBe((string) $page->getKey());
});

it('shows Preview as a button with an icon and its name, and as the icon alone on a phone', function (): void {
    test()->actingAsAdmin();
    $preview = editorFor(pageInState('draft'))->getAction('previewDraftPage');
    assert($preview instanceof Action);

    expect($preview->isButton())->toBeTrue()
        ->and($preview->getIcon())->not->toBeNull()
        ->and($preview->getLabeledFromBreakpoint())->toBe('sm')
        ->and($preview->getLabel())->toBe('Preview')
        ->and($preview->getTooltip())->not->toBeEmpty();
});

/**
 * What More shows, in order: a list of names for each group between two lines.
 *
 * @return list<list<string>>
 */
function visibleMoreGroups(EditPage $component): array
{
    $more = collect($component->getCachedHeaderActions())->last();
    assert($more instanceof ActionGroup);

    return array_values(collect($more->getActions())
        ->filter(static fn (Action|ActionGroup $group): bool => $group instanceof ActionGroup && $group->isVisible())
        ->map(static fn (ActionGroup $group): array => array_keys(array_filter($group->getFlatActions(), static fn (Action $action): bool => $action->isVisible())))
        ->all());
}

it('lists Sitemap, Replicate, what packages add and Delete in More, then the developer tools under one heading', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([
        Action::make('packageExtra')->label('Package extra'),
        Action::make('sitemap')->label('Sitemap'),
    ]);

    expect(visibleMoreGroups(editorFor(pageInState('published'))))->toBe([
        ['sitemap', 'replicate'],
        ['packageExtra'],
        ['delete'],
        ['developerTools', 'frontendResourceDiagnostics', 'frontendSourceMap'],
    ]);
});

it('shows neither the developer tools nor their heading to somebody without that right', function (): void {
    $page = pageInState('published');
    test()->actingAs(pageAuthor($page));

    $names = array_merge(...visibleMoreGroups(editorFor($page)));

    expect($names)->not->toContain('developerTools')
        ->not->toContain('frontendResourceDiagnostics')
        ->not->toContain('frontendSourceMap')
        ->and(pageTop($page)->querySelector('[data-menu-heading]'))->toBeNull();
});

it('never repeats in More what the screen shows already', function (string $state): void {
    test()->actingAsAdmin();
    $page = pageInState($state);
    $html = HTMLDocument::createFromString(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html(), LIBXML_NOERROR);
    $menu = $html->querySelector('.fi-header .fi-ac > :last-child .fi-dropdown-panel');
    assert($menu instanceof Element);
    $words = static fn (Element $element): string => trim((string) preg_replace('/\s+/', ' ', (string) $element->textContent));
    $inMenu = array_map($words, iterator_to_array($menu->querySelectorAll('.fi-dropdown-list-item'), false));
    $menu->remove();
    $onScreen = array_map($words, iterator_to_array($html->querySelectorAll('button, a'), false));

    expect($inMenu)->toContain('Replicate')
        ->and($onScreen)->toContain('Preview', 'History')
        ->and(array_values(array_intersect($inMenu, $onScreen)))->toBe([]);
})->with(['draft', 'published']);

it('keeps Save version for somebody who cannot publish behind the arrow of Send for review', function (): void {
    $page = pageInState('draft');
    test()->actingAs(pageAuthor($page));
    $component = editorFor($page);

    expect(visibleTopLevelHeaderNames($component))->toBe(['sendForReview', 'publish-menu', 'previewDraftPage'])
        ->and(publishMenuNames($component))->toBe(['saveDraft'])
        ->and($component->getCachedHeaderActions()[1]->getLabel())->toBe(__('capell-admin::button.save_version'));
});

it('makes Save version the button once the page waits for review, at once and when it is opened again', function (): void {
    $page = pageInState('draft');
    test()->actingAs(pageAuthor($page));
    $sent = editorSentForReview($page);

    foreach ([$sent, editorFor($page)] as $component) {
        expect(visibleTopLevelHeaderNames($component))->toBe(['saveDraft', 'publish-menu', 'previewDraftPage'])
            ->and(publishMenuNames($component))->toBe(['sendForReview'])
            ->and($component->getAction('saveDraft')?->getColor())->toBe('primary');
    }
});

it('opens a page that is in the bin, with Restore as its button and History under More', function (): void {
    test()->actingAsAdmin();
    $page = pageInState('binned');

    test()->get(PageResource::getUrl('edit', ['record' => $page]))->assertOk()->assertDontSeeLivewire(PublishStatusPanel::class);

    $component = editorFor($page);

    // The Publish panel, which has the link to History otherwise, is not there.
    expect(visibleTopLevelHeaderNames($component)[0])->toBe('restore')
        ->and(moreMenuNames($component))->toContain(EditPage::VERSION_HISTORY_ACTION);
});

it('keeps a page in the bin for reading: nothing is typed or saved until it is restored', function (): void {
    test()->actingAsAdmin();
    $page = pageInState('binned');
    $name = $page->name;

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful();
    $component = $editor->instance();
    assert($component instanceof EditPage);

    expect($component->getSchema('form')?->isDisabled())->toBeTrue();

    // No button offers these on a page in the bin; a call made by hand changes nothing either.
    $editor->set('data.name', 'Typed in the bin')->call('save')->call('saveAndPublish');

    expect($page->refresh()->name)->toBe($name)
        ->and($page->trashed())->toBeTrue();
});

it('opens a restored page afresh, so Publish stands where Restore was', function (): void {
    test()->actingAsAdmin();
    $page = pageInState('binned');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('restore')
        ->assertRedirect(PageResource::getUrl('edit', ['record' => $page]));

    expect($page->refresh()->trashed())->toBeFalse()
        ->and(visibleTopLevelHeaderNames(editorFor($page))[0])->toBe('save');
});

it('lets the lists behind the arrow and More scroll inside the window', function (): void {
    test()->actingAsAdmin();

    $menus = array_values(array_filter(
        editorFor(unpublishedPage())->getCachedHeaderActions(),
        static fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup,
    ));

    expect($menus)->toHaveCount(2);

    foreach ($menus as $menu) {
        expect($menu->getDropdownMaxHeight())->toBe('max(12rem, calc(100dvh - 14rem))');
    }
});

it('has the name of the page as its heading, with no package to put it there', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Fish & chips <b>today</b>']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtmlInOrder(['fi-header-heading', '<span class="capell-record-name" title="Fish &amp; chips &lt;b&gt;today&lt;/b&gt;">Fish &amp; chips &lt;b&gt;today&lt;/b&gt;</span>']);
});

it('hides no picture of a button at the top of the page form, at any width', function (): void {
    $css = (string) file_get_contents(dirname(__DIR__, 6) . '/resources/css/capell-admin.css');
    preg_match_all('/([^{}]*\.fi-icon[^{}]*)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $hiding = array_filter($rules, static fn (array $rule): bool => str_contains($rule[1], '.fi-header') && preg_match('/display:\s*none/', $rule[2]) === 1);

    expect($css)->toContain('.fi-loading-indicator')
        ->and($hiding)->toBe([]);
});
