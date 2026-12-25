<?php

declare(strict_types=1);

use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Enums\AdminFormActionPositionEnum;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Filament\Actions\Page\CreatePageAction;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Str;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('can save an existing page as draft from the edit page', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $languages = $site->siteDomains->map->language_id;

    $page = Page::factory()->site($site)->create();

    $languages->each(function (int $languageId) use ($page): void {
        $page->translations()->save(
            Translation::factory()->make([
                'language_id' => $languageId,
                'title' => Str::title($page->name . ' ' . $languageId),
            ]),
        );
    });

    $updatedName = 'Updated Draft Name';

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => $updatedName,
        ])
        ->call('saveAsDraft')
        ->assertHasNoFormErrors()
        ->assertNotified();

    assertDatabaseHas(Page::class, ['name' => $updatedName]);
});

it('lets a site content editor save a default-group page as draft without editing its blueprint or shared layout', function (): void {
    $site = Site::factory()->hasSiteDomains()->createOne();
    $blueprint = Blueprint::factory()->page()->group(BlueprintGroupEnum::Default->value)->createOne();
    $layout = Layout::factory()->site($site)->createOne();
    $page = Page::factory()->site($site)->type($blueprint)->layout($layout)->withTranslations()->createOne(['visible_from' => PagePublishSentinel::draftValue()]);
    $blueprintAttributes = $blueprint->refresh()->getAttributes();
    $layoutAttributes = $layout->refresh()->getAttributes();
    $permissions = ['View:Page', 'Update:Page'];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $role = Role::findOrCreate('default-page-draft-editor', 'web');
    $role->syncPermissions($permissions);

    $editor = test()->createUserWithRole($role);
    $editor->assignedSiteIds = collect([$site->getKey()]);

    test()->actingAs($editor);

    expect($editor->getAllPermissions()->pluck('name')->sort()->values()->all())->toBe(['Update:Page', 'View:Page']);
    expect($editor->can('update', $page))->toBeTrue()
        ->and($editor->can('update', $blueprint))->toBeFalse()
        ->and($editor->can('update', $layout))->toBeFalse()
        ->and($editor->can('editLayout', $layout))->toBeFalse();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        ->assertFormSet(['blueprint_id' => $blueprint->getKey()])
        ->fillForm(['name' => 'Saved default-group draft'])
        ->call('saveAsDraft')
        ->assertHasNoFormErrors()
        ->assertNotified();

    assertDatabaseHas(Page::class, [
        'id' => $page->getKey(),
        'name' => 'Saved default-group draft',
        'blueprint_id' => $blueprint->getKey(),
        'layout_id' => $layout->getKey(),
        'site_id' => $site->getKey(),
    ]);
    expect($blueprint->refresh()->getAttributes())->toBe($blueprintAttributes);
    expect($layout->refresh()->getAttributes())->toBe($layoutAttributes);
});

it('delegates edit page draft operations to the workspace draft handler when installed', function (): void {
    $page = Page::factory()->withTranslations()->create();
    $handler = new class
    {
        /** @var list<array{method: string, arguments: array<int, mixed>}> */
        public array $calls = [];

        public function saveAsDraft(EditPage $component): void
        {
            $this->calls[] = ['method' => 'saveAsDraft', 'arguments' => [$component->record->getKey()]];
        }

        /** @param array<string, mixed> $location */
        public function saveAsDraftWithLocation(EditPage $component, array $location): void
        {
            $this->calls[] = ['method' => 'saveAsDraftWithLocation', 'arguments' => [$component->record->getKey(), $location]];
        }

        public function deletePageDraft(EditPage $component, int $draftId): void
        {
            $this->calls[] = ['method' => 'deletePageDraft', 'arguments' => [$component->record->getKey(), $draftId]];
        }

        public function redirectToLive(EditPage $component): void
        {
            $this->calls[] = ['method' => 'redirectToLive', 'arguments' => [$component->record->getKey()]];
        }
    };

    app()->instance('capell.workspace.page-draft-handler', $handler);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        ->call('saveAsDraft')
        ->call('saveAsDraftWithLocation', ['site_id' => $page->site_id])
        ->call('deletePageDraft', 123)
        ->call('redirectToLive');

    expect($handler->calls)->toBe([
        ['method' => 'saveAsDraft', 'arguments' => [$page->getKey()]],
        ['method' => 'saveAsDraftWithLocation', 'arguments' => [$page->getKey(), ['site_id' => $page->site_id]]],
        ['method' => 'deletePageDraft', 'arguments' => [$page->getKey(), 123]],
        ['method' => 'redirectToLive', 'arguments' => [$page->getKey()]],
    ]);
});

it('can create a new page as draft from the create page', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $type = Blueprint::factory()->page()->create();

    $newData = Page::factory()->make();

    Livewire::test(CreatePage::class)
        ->assertSuccessful()
        ->set('data.translations', [])
        ->fillForm([
            'name' => $newData->name,
            'blueprint_id' => $type->id,
            'translations' => [
                (string) Str::uuid() => [
                    'language_id' => $language->id,
                    'title' => $newData->name,
                ],
            ],
        ])
        ->call('createAsDraft')
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.saved_as_draft'));

    assertDatabaseHas(Page::class, [
        'name' => $newData->name,
        'site_id' => $site->id,
    ]);
});

it('can save as draft via CreatePageAction modal from the editor', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->hasSiteDomains()->create();
    $type = Blueprint::factory()->page()->create();

    $newData = Page::factory()->make();
    $slug = str($newData->name)->slug()->toString();

    // The editor's create action adds a sub-page, so the parent needs the site's translations.
    Livewire::test(EditPage::class, ['record' => Page::factory()->site($site)->withTranslations()->createOne()->getRouteKey()])
        ->assertSuccessful()
        ->mountAction(TestAction::make(CreatePageAction::class))
        ->set('mountedActions.0.data.translations', [])
        ->fillForm([
            'site_id' => $site->id,
            'blueprint_id' => $type->id,
            'name' => $newData->name,
        ])
        ->set(
            'mountedActions.0.data.translations',
            $site->languages->mapWithKeys(fn (Language $language): array => [
                (string) Str::uuid() => [
                    'language_id' => $language->getKey(),
                    'title' => $newData->name,
                    'meta' => ['slug' => $slug],
                ],
            ])
                ->toArray(),
        )
        ->callMountedAction(arguments: ['draft' => true])
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.saved_as_draft'));

    assertDatabaseHas(Page::class, [
        'name' => $newData->name,
        'blueprint_id' => $type->id,
        'site_id' => $site->id,
    ]);
});

it('can save as draft via CreatePageAction modal from the edit page', function (): void {
    $page = Page::factory()->withTranslations()->create();
    $type = Blueprint::factory()->page()->create();
    $language = $page->site->language;

    $newData = Page::factory()->make();
    $slug = str($newData->name)->slug()->toString();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        ->mountAction(TestAction::make(CreatePageAction::class))
        ->set('mountedActions.0.data.translations', [])
        ->fillForm([
            'blueprint_id' => $type->id,
            'name' => $newData->name,
            'parent_id' => null,
            'translations' => [
                (string) Str::uuid() => [
                    'language_id' => $language->id,
                    'title' => $newData->name,
                    'meta' => ['slug' => $slug],
                ],
            ],
        ])
        ->callMountedAction(arguments: ['draft' => true])
        ->assertHasNoFormErrors()
        ->assertNotified(__('capell-admin::message.saved_as_draft'));

    assertDatabaseHas(Page::class, [
        'name' => $newData->name,
    ]);

    assertDatabaseHas(Page::class, [
        'name' => $page->name,
    ]);
});

it('shows standard notification when normal create is used instead of draft', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->hasSiteDomains()->create();
    $type = Blueprint::factory()->page()->create();

    $newData = Page::factory()->make();
    $slug = str($newData->name)->slug()->toString();

    // The editor's create action adds a sub-page, so the parent needs the site's translations.
    Livewire::test(EditPage::class, ['record' => Page::factory()->site($site)->withTranslations()->createOne()->getRouteKey()])
        ->assertSuccessful()
        ->mountAction(TestAction::make(CreatePageAction::class))
        ->set('mountedActions.0.data.translations', [])
        ->fillForm([
            'site_id' => $site->id,
            'blueprint_id' => $type->id,
            'name' => $newData->name,
        ])
        ->set(
            'mountedActions.0.data.translations',
            $site->languages->mapWithKeys(fn (Language $language): array => [
                (string) Str::uuid() => [
                    'language_id' => $language->getKey(),
                    'title' => $newData->name,
                    'meta' => ['slug' => $slug],
                ],
            ])
                ->toArray(),
        )
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotNotified(__('capell-admin::message.saved_as_draft'));

    assertDatabaseHas(Page::class, [
        'name' => $newData->name,
        'site_id' => $site->id,
    ]);
});

it('holds the buttons of a new page while a file is still uploading, and never Cancel', function (AdminFormActionPositionEnum $position): void {
    $settings = AdminSettings::instance();
    $settings->form_action_position = $position;
    $settings->save();
    Site::factory()->recycle(Language::factory()->createOne())->withTranslations()->create();
    Blueprint::factory()->page()->create();

    $html = Livewire::test(CreatePage::class)->html();
    preg_match_all('/data-capell-waits-for-uploads="([^"]+)"/', $html, $held);

    // Save and publish, Save as draft, and one more.
    expect(array_unique($held[1]))->toBe([__('capell-admin::message.wait_for_upload')])
        ->and($held[1])->toHaveCount(3);
})->with(AdminFormActionPositionEnum::cases());

it('saves a version without publishing when no workspace draft handler is installed', function (AdminFormActionPositionEnum $position): void {
    $settings = AdminSettings::instance();
    $settings->form_action_position = $position;
    $settings->save();

    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->addCentury(), 'visible_until' => null]);

    $livewire = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('saveDraft')
        ->assertActionHasLabel('saveDraft', __('capell-admin::button.save_version'))
        ->fillForm(['name' => 'Plain draft save'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Plain draft save')
        ->and($page->isPending())->toBeTrue();

    $component = $livewire->instance();
    $drafts = collect($component->getCachedHeaderActions())
        ->flatMap(fn (Action|ActionGroup $action): array => $action instanceof ActionGroup ? array_values($action->getFlatActions()) : [$action])
        ->filter(fn (Action $action): bool => in_array($action->getName(), ['saveDraft', 'saveAsDraft'], true) && $action->isVisible());

    expect($drafts)->toHaveCount(1)
        ->and(new ReflectionMethod($component, 'getFormActions')->invoke($component))->toBe([]);
})->with(AdminFormActionPositionEnum::cases());

it('puts Save version in the Publish menu and an extension draft action under More', function (bool $grouped): void {
    resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
        zone: AdminZone::PageEditFormActions,
        key: 'tests.workspace.draft',
        resolver: static function () use ($grouped): array {
            $action = Action::make('saveAsDraft')->label('Workspace draft save');

            return [$grouped ? ActionGroup::make([ActionGroup::make([$action])]) : $action];
        },
    ));
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->addCentury(), 'visible_until' => null]);

    $livewire = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('saveDraft');
    $component = $livewire->instance();
    $topLevel = collect($component->getCachedHeaderActions())
        ->reject(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup)
        ->map(fn (Action $action): ?string => $action->getName())
        ->all();
    $publishMenu = collect($component->getCachedHeaderActions())
        ->first(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup && $action->getLabel() === __('capell-admin::button.publish_options'));
    $publishMenuNames = array_keys(expectPresent($publishMenu)->getFlatActions());
    $actions = collect($component->getCachedHeaderActions())
        ->flatMap(fn (Action|ActionGroup $action): array => $action instanceof ActionGroup ? array_values($action->getFlatActions()) : [$action])
        ->filter(fn (Action $action): bool => $action->getName() === 'saveAsDraft');

    expect($actions)->toHaveCount(1)
        ->and(expectPresent($actions->first())->getLabel())->toBe('Workspace draft save')
        ->and($topLevel)->toContain('save')->not->toContain('saveDraft')->not->toContain('saveAsDraft')
        ->and($publishMenuNames)->toContain('saveDraft')->not->toContain('saveAsDraft')
        ->and(expectPresent($actions->first())->getKeyBindings())->toBeNull();
})->with(['direct' => false, 'nested group' => true]);

it('saves this page in place from Save draft even with a workspace draft handler installed', function (): void {
    $handler = new class
    {
        /** @var list<string> */
        public array $calls = [];

        public function saveAsDraft(EditPage $component): void
        {
            $this->calls[] = 'saveAsDraft';
        }

        /** @param array<string, mixed> $location */
        public function saveAsDraftWithLocation(EditPage $component, array $location): void
        {
            $this->calls[] = 'saveAsDraftWithLocation';
        }
    };
    app()->instance('capell.workspace.page-draft-handler', $handler);
    $visibleFrom = now()->addCentury()->startOfSecond();
    $page = Page::factory()->withTranslations()->create(['visible_from' => $visibleFrom, 'visible_until' => null]);
    $pages = Page::query()->withoutGlobalScopes()->count();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Saved in place'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    $page->refresh();

    expect($handler->calls)->toBe([])
        ->and($page->name)->toBe('Saved in place')
        ->and($page->visible_from?->toDateTimeString())->toBe($visibleFrom->toDateTimeString())
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe($pages);
});

it('never puts a draft save beside Save changes on a live page, leaving a package draft save under More', function (): void {
    resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
        zone: AdminZone::PageEditFormActions,
        key: 'tests.workspace.draft',
        resolver: static fn (): array => [Action::make('saveAsDraft')->label('Workspace draft save')],
    ));
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('saveDraft')
        ->instance();

    assert($component instanceof EditPage);

    $topLevel = collect($component->getCachedHeaderActions())
        ->reject(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup || ! $action->isVisible())
        ->map(fn (Action $action): ?string => $action->getName())
        ->all();
    $more = collect($component->getCachedHeaderActions())
        ->filter(fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup)
        ->flatMap(fn (ActionGroup $group): array => array_keys($group->getFlatActions()))
        ->all();

    expect($topLevel)->not->toContain('saveAsDraft')->not->toContain('saveDraft')
        ->and($more)->toContain('saveAsDraft');
});
