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
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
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
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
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
 * The header's own buttons in order: the names of actions, and "menu" for the arrow.
 *
 * @return list<string>
 */
function headerButtons(EditPage $component): array
{
    return array_values(array_map(
        static fn (Action|ActionGroup $action): string => $action instanceof Action ? (string) $action->getName() : 'menu',
        array_filter($component->getCachedHeaderActions(), static fn (Action|ActionGroup $action): bool => $action->isVisible()),
    ));
}

/**
 * What the arrow opens, in order: a list of names for each group between two lines.
 *
 * @return list<list<string>>
 */
function menuGroups(EditPage $component): array
{
    $menu = collect($component->getCachedHeaderActions())->last();
    assert($menu instanceof ActionGroup);

    return array_values(collect($menu->getActions())
        ->filter(static fn (Action|ActionGroup $group): bool => $group instanceof ActionGroup && $group->isVisible())
        ->map(static fn (ActionGroup $group): array => array_keys(array_filter($group->getFlatActions(), static fn (Action $action): bool => $action->isVisible())))
        ->all());
}

/** @return list<string> */
function menuNames(EditPage $component): array
{
    return array_merge(...menuGroups($component));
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

it('gives a page that is not live one button, Publish, with everything else behind its arrow', function (): void {
    test()->actingAsAdmin();

    $component = editorFor(unpublishedPage());

    expect(headerButtons($component))->toBe(['save', 'menu'])
        ->and(menuGroups($component)[0])->toBe(['saveDraft', 'schedulePage'])
        ->and(menuGroups($component)[1])->toContain('replicate', 'delete')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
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

    expect($held)->toContain('save', 'saveDraft', 'schedulePage', 'sendForReview', 'submitPageForReview')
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

it('gives a live page one button, Save, with Save as draft, Schedule and Unpublish first behind its arrow', function (): void {
    test()->actingAsAdmin();

    $component = editorFor(Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]));

    expect(headerButtons($component))->toBe(['save', 'menu'])
        ->and(menuGroups($component)[0])->toBe(['saveDraft', 'schedulePage', 'unpublishPage'])
        ->and($component->getAction('saveDraft')?->getLabel())->toBe('Save as draft')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('publishes the page with its changes from the Publish button', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Published from the header'])
        ->callAction('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Saved. Visitors see your changes now.')
        ->assertDispatched('page-publish-state-changed', pageId: (int) $page->getKey())
        ->assertActionHasLabel('save', 'Save');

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
        ->assertNotNotified('Saved. Visitors see your changes now.');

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
        ->assertNotNotified('Saved. Visitors see your changes now.');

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

    expect(headerButtons($component))->toContain('submitPageForReview')
        ->not->toContain('save')
        ->and(menuNames($component))->not->toContain('submitPageForReview')
        ->and(colouredHeaderButtons($component))->toBe(['submitPageForReview'])
        ->and($component->getAction('submitPageForReview')?->getLabel())->toBe(__('capell-admin::button.send_for_review'));
});

it('keeps Submit for review under More for someone who can publish', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([Action::make('submitPageForReview')->label('Submit for review')]);

    $component = editorFor(unpublishedPage());

    expect(menuNames($component))->toContain('submitPageForReview')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('moves every contributed action under More, the AI Assistant as well', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([
        Action::make('ai-assistant')->label('AI Assistant')->color('primary'),
        Action::make('packageExtra')->label('Package extra')->color('primary'),
    ]);

    $component = editorFor(unpublishedPage());

    expect(headerButtons($component))->toBe(['save', 'menu'])
        ->and(menuNames($component))->toContain('ai-assistant', 'packageExtra')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('moves a header action a subclass appends under More', function (): void {
    test()->actingAsAdmin();

    $component = editorFor(unpublishedPage(), EditPageWithAppendedHeaderAction::class);

    expect(headerButtons($component))->not->toContain('appendedBySubclass')
        ->and(menuNames($component))->toContain('appendedBySubclass')
        ->and(colouredHeaderButtons($component))->toBe(['save']);
});

it('keeps Add sub-page out of More, ready for the list of children to open it under this page', function (): void {
    test()->actingAsAdmin();
    $page = unpublishedPage();

    expect(menuNames(editorFor($page)))->not->toContain('create');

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
        ->and($scheduled->getAction('save')?->getKeyBindings())->toBeNull()
        ->and($scheduled->getAction('saveDraft')?->getKeyBindings())->toBe(['mod+s'])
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

    // The button says Restore, so the message says that it happened in the same word.
    expect(__($message))->toContain('restored')
        ->and(__($direction->actionLabelKey()))->toBe('Restore')
        ->and(__($direction->summaryKey(), ['version' => 3]))->toContain('Restored');
})->with([
    'back' => [RollbackDirection::Back, 'capell-admin::event-sourcing.rollback_done'],
    'forward' => [RollbackDirection::Forward, 'capell-admin::event-sourcing.roll_forward_done'],
]);

it('shows a badge with an eye beside the status when an extension can preview the page, and no button for it', function (): void {
    test()->actingAsAdmin();
    $badge = static fn (Page $page): ?Element => pageTop($page)->querySelector('.capell-record-badge [data-page-preview]');
    $live = pageInState('published');

    expect($badge($live))->toBeNull()->and($badge(unpublishedPage()))->toBeNull();

    app()->instance('tests.preview-extender', new readonly class implements PagePreviewActionExtender
    {
        /** @return list<Action> */
        public function actions(): array
        {
            return [Action::make('hiddenPreview')->hidden(), Action::make('peekPagePreview')->label('Preview')];
        }
    });
    app()->tag(['tests.preview-extender'], PagePreviewActionExtender::TAG);

    $page = unpublishedPage();
    // A live page keeps its place free until something is typed, so nothing else moves.
    expect(trim((string) $badge($page)?->textContent))->toBe('Preview')
        ->and($badge($page)?->getAttribute('class'))->not->toContain('invisible')
        ->and($badge($page)?->querySelector('.fi-badge svg'))->not->toBeNull()
        ->and($badge($live)?->getAttribute('class'))->toContain('invisible')
        ->and(headerButtons(editorFor($page)))->toBe(['save', 'menu'])
        ->and(menuNames(editorFor($page)))->not->toContain('peekPagePreview');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->mountAction('peekPagePreview')->assertHasNoErrors();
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
    return trim((string) pageTop($page)->querySelector('.capell-record-badge')?->textContent);
}

dataset('page states', [
    'draft' => ['draft', 'Draft'],
    'scheduled' => ['scheduled', 'Scheduled'],
    'published' => ['published', 'Live'],
    'unpublished' => ['unpublished', 'Not live'],
    'binned' => ['binned', 'Not live'],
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

it('never shows more than the one button and its arrow, however many an extension adds and whoever is looking', function (string $state, string $badge): void {
    $page = pageInState($state);
    contributeEditPageHeaderActions([
        Action::make('ai-assistant')->label('AI Assistant')->button()->color('primary'),
        Action::make('openVisualEditor')->label('Visual editor'),
        Action::make('submitPageForReview')->label('Submit for review'),
        ...array_map(static fn (int $number): Action => Action::make('extra' . $number)->label('Extra ' . $number)->color('primary'), range(1, 6)),
    ]);

    foreach ([test()->createUserWithRole('super_admin'), pageAuthor($page)] as $person) {
        test()->actingAs($person);
        $buttons = headerButtons(editorFor($page));

        expect(array_pop($buttons))->toBe('menu')->and(count($buttons))->toBeLessThanOrEqual(1);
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

it('gives somebody who cannot publish one button, Save draft', function (string $state): void {
    $page = pageInState($state);
    test()->actingAs(pageAuthor($page));
    $component = editorFor($page);

    expect(headerButtons($component)[0])->toBe('saveDraft')
        ->and(colouredHeaderButtons($component))->toBe(['saveDraft'])
        ->and($component->getAction('saveDraft')?->getLabel())->toBe('Save draft')
        ->and(array_intersect(menuNames($component), ['save', 'schedulePage', 'unpublishPage']))->toBe([]);
})->with(['draft', 'scheduled', 'published', 'unpublished']);

it('lists Sitemap, Replicate, Delete and what extensions add after the ways of saving, then the developer tools under one heading', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([
        Action::make('packageExtra')->label('Package extra'),
        Action::make('sitemap')->label('Sitemap'),
    ]);

    expect(menuGroups(editorFor(pageInState('published'))))->toBe([
        ['saveDraft', 'schedulePage', 'unpublishPage'],
        ['sitemap', 'replicate', 'delete', 'packageExtra'],
        ['developerTools', 'frontendResourceDiagnostics', 'frontendSourceMap'],
    ]);
});

it('shows neither the developer tools nor their heading to somebody without that right', function (): void {
    $page = pageInState('published');
    test()->actingAs(pageAuthor($page));

    $names = menuNames(editorFor($page));

    expect($names)->not->toContain('developerTools')
        ->not->toContain('frontendResourceDiagnostics')
        ->not->toContain('frontendSourceMap')
        ->and(pageTop($page)->querySelector('[data-menu-heading]'))->toBeNull();
});

it('never repeats in the menu what the screen shows already', function (string $state): void {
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
        ->and($onScreen)->toContain('History')
        ->and(array_values(array_intersect($inMenu, $onScreen)))->toBe([]);
})->with(['draft', 'published']);

it('opens a page that is in the bin, with Restore as its button', function (): void {
    test()->actingAsAdmin();
    $page = pageInState('binned');

    test()->get(PageResource::getUrl('edit', ['record' => $page]))->assertOk()->assertDontSeeLivewire(PublishStatusPanel::class);

    expect(headerButtons(editorFor($page))[0])->toBe('restore');

    // It has no Publish box, which holds the link to its history otherwise.
    expect(menuNames(editorFor($page)))->toContain(EditPage::VERSION_HISTORY_ACTION)
        ->and(menuNames(editorFor(pageInState('published'))))->not->toContain(EditPage::VERSION_HISTORY_ACTION);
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
        ->and(headerButtons(editorFor($page))[0])->toBe('save');
});

it('lets the list behind the arrow scroll inside the window', function (): void {
    test()->actingAsAdmin();

    $menus = array_values(array_filter(
        editorFor(unpublishedPage())->getCachedHeaderActions(),
        static fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup,
    ));

    expect($menus)->toHaveCount(1)
        ->and($menus[0]->getDropdownMaxHeight())->toBe('max(12rem, calc(100dvh - 14rem))');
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

it('puts an extension’s Send back first behind the arrow, above Core’s own ways to save', function (): void {
    test()->actingAsAdmin();
    contributeEditPageHeaderActions([
        Action::make('openVisualEditor')->label('Visual editor'),
        Action::make('sendBack')->label('Send back'),
    ]);

    [$saving, $page] = menuGroups(editorFor(pageInState('draft')));

    expect($saving)->toBe(['sendBack', 'saveDraft', 'schedulePage'])
        ->and($page)->toContain('openVisualEditor')->not->toContain('sendBack');
});

it('asks a contributed button once whether it is shown while the editor is drawn, and again for the next answer', function (): void {
    test()->actingAsAdmin();
    $asked = 0;
    $switch = (object) ['isShown' => true];
    contributeEditPageHeaderActions([
        Action::make('sendBack')
            ->visible(function (?Page $record) use (&$asked, $switch): bool {
                $asked++;

                return $switch->isShown && $record instanceof Page;
            })
            ->action(function () use ($switch): void {
                $switch->isShown = false;
            }),
        Action::make('neverShown')->hidden(),
        Action::make('notAllowed')->authorize(static fn (): bool => false),
    ]);

    $editor = Livewire::test(EditPage::class, ['record' => unpublishedPage()->getRouteKey()])->assertSuccessful();

    // Once while it is drawn, and at most a few times before that, when the header is put together.
    expect($asked)->toBeLessThanOrEqual(5);

    $editor->assertActionVisible('sendBack')
        ->assertActionHidden('neverShown')
        ->assertActionHidden('notAllowed')
        ->callAction('sendBack')
        ->assertActionHidden('sendBack');
});

it('asks who is a super admin a few times at most for the whole page editor', function (): void {
    // A user whose roles are read as on an installed site: the plain user of these tests answers by itself.
    config(['auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    $admin = RealSiteScopedAdminResourceUser::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
    $admin->assignGlobalRole('super_admin');

    test()->actingAs($admin);
    $page = unpublishedPage();
    $asked = [];
    DB::listen(static function (QueryExecuted $query) use (&$asked): void {
        if (str_starts_with($query->sql, 'select exists(select * from "model_has_roles"')) {
            $asked[] = json_encode($query->bindings);
        }
    });

    // What the test wrote to set this up is not part of the request.
    DB::connection()->forgetRecordModificationState();
    test()->get(EditPage::getUrl(['record' => $page]))->assertOk();

    expect(count($asked))->toBeLessThanOrEqual(3);
});

it('tells a contributed button what it was opened with when it asks whether it is shown', function (): void {
    test()->actingAsAdmin();
    $sent = 0;
    contributeEditPageHeaderActions([
        Action::make('sendBack')
            ->visible(static fn (array $arguments): bool => ($arguments['step'] ?? null) === 'review')
            ->action(function () use (&$sent): void {
                $sent++;
            }),
    ]);

    Livewire::test(EditPage::class, ['record' => unpublishedPage()->getRouteKey()])
        ->assertActionHidden('sendBack')
        ->callAction(TestAction::make('sendBack')->arguments(['step' => 'review']));

    expect($sent)->toBe(1);
});
