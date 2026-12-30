<?php

declare(strict_types=1);

use Capell\Admin\Enums\AdminFormActionPositionEnum;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\ThemeSelect;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\HeaderActions\ArrangeHeaderActions;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page as PageModel;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\HTMLDocument;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Field;
use Filament\Pages\BasePage;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @return list<string>
 */
function topLevelHeaderButtons(Page $page): array
{
    return array_values(array_map(
        static fn (Action|ActionGroup $action): string => $action instanceof ActionGroup ? 'menu' : (string) $action->getName(),
        $page->getCachedHeaderActions(),
    ));
}

it('names the logo that leads to the dashboard', function (): void {
    $page = HTMLDocument::createFromString((string) $this->get('/admin')->assertOk()->getContent(), LIBXML_NOERROR);
    $logo = $page->querySelector('.fi-topbar-start > a svg');

    expect($logo?->getAttribute('role'))->toBe('img')
        ->and($logo?->getAttribute('aria-label'))->toBe('Capell');
});

it('shows save as the only header button and puts the rest in the More menu on Site edit', function (): void {
    $settings = AdminSettings::instance();
    $settings->form_action_position = AdminFormActionPositionEnum::AboveForm;
    $settings->save();

    $site = Site::factory()->createOne();

    $page = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->assertSee(__('capell-admin::button.more'))
        ->instance();

    $menu = $page->getCachedHeaderActions()[1];
    assert($menu instanceof ActionGroup);
    $menuNames = array_keys($menu->getFlatActions());

    expect(topLevelHeaderButtons($page))->toBe(['save', 'menu'])
        ->and($menuNames)->toContain('cancel', 'delete');
});

it('offers no other primary button on Site edit when Save sits below the form, and lists Delete last and apart in the More menu', function (): void {
    $settings = AdminSettings::instance();
    $settings->form_action_position = AdminFormActionPositionEnum::BelowForm;
    $settings->save();

    $site = Site::factory()->createOne();

    $page = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->instance();

    $menu = $page->getCachedHeaderActions()[0] ?? null;
    assert($menu instanceof ActionGroup);
    $entries = $menu->getActions();
    $last = end($entries);
    assert($last instanceof ActionGroup);

    expect(topLevelHeaderButtons($page))->toBe(['menu'])
        ->and($menu->getLabel())->toBe(__('capell-admin::button.more'))
        ->and(array_keys($last->getFlatActions()))->toBe(['delete'])
        ->and(count($entries))->toBeGreaterThan(1);
});

it('shows Reset to default on its own on a built-in role, which has no delete action', function (): void {
    $role = Role::findOrCreate('editor', 'web');
    $role->givePermissionTo(Permission::findOrCreate('custom.permission', 'web'));

    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->assertSuccessful()
        ->assertActionHidden('delete')
        ->instance();

    expect(topLevelHeaderButtons($page))->toBe(['resetRolePermissions']);
});

it('keeps the header actions working from inside the More menu', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->callAction('delete')
        ->assertHasNoActionErrors();

    expect($site->refresh()->trashed())->toBeTrue();
});

it('puts the content of a site in tabs, with its settings beside them', function (): void {
    $site = Site::factory()->createOne();
    $schema = expectPresent(Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->assertSuccessful()->instance()->getSchema('form'));
    $layout = $schema->getComponents()[0];
    assert($layout instanceof FixedWidthSidebar);
    $tabs = $layout->getChildSchema('main')?->getComponents()[0] ?? null;
    assert($tabs instanceof Tabs);
    $names = static fn (?Schema $part): array => array_map(static fn (Field $field): string => $field->getName(), array_values($part?->getFlatFields() ?? []));
    $keys = [];
    $labels = [];

    foreach ($tabs->getChildSchema()?->getComponents() ?? [] as $tab) {
        assert($tab instanceof Tab);
        $keys[] = $tab->getKey();
        $label = $tab->getLabel();
        $labels[] = is_string($label) ? $label : null;
    }

    expect($labels)->toBe(['Content', 'Contact', 'Brand'])
        // Bug caught: two tabs with one key opened together.
        ->and(array_unique($keys))->toHaveCount(3)
        ->and($names($layout->getChildSchema('sidebar')))->toContain('status', 'name', 'theme_id', 'language_id', 'order', 'default');
});

it('shows related sites only when there is another site, and keeps a choice while it is not shown', function (): void {
    $site = Site::factory()->createOne(['meta' => ['related' => [999]]]);
    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->assertFormFieldDoesNotExist('meta.related')->call('save')->assertHasNoErrors();
    expect(data_get($site->refresh()->meta, 'related'))->toBe([999]);

    Site::factory()->createOne();
    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->assertFormFieldExists('meta.related');
});

it('says nothing under the name of a layout but what is wrong with it', function (): void {
    $layout = Layout::factory()->createOne(['status' => true]);
    PageModel::factory()->for($layout)->createOne();
    $subheading = static fn (): ?string => ($html = Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])->instance()->getSubheading()) === null ? null : (string) $html;

    expect($subheading())->toBeNull();

    $layout->update(['status' => false]);

    expect($subheading())->toContain(__('capell-admin::form.disabled'))
        ->not->toContain(__('capell-admin::table.total_pages') . ':');
});

it('drops the empty site type subtitle on Site edit', function (): void {
    $site = Site::factory()->createOne();

    $page = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->instance();

    expect($page->getSubheading())->toBeNull();
});

it('shows each theme preview as a small icon beside its name in the theme select', function (): void {
    $theme = Theme::factory()->createOne([
        'name' => 'Harbour',
        'admin' => ['image' => 'themes/harbour.png'],
    ]);
    $site = Site::factory()->createOne(['theme_id' => $theme->getKey()]);

    $page = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->assertDontSee('max-h-32', false)
        ->instance();

    $select = array_find(
        $page->form->getFlatComponents(withHidden: true),
        static fn (mixed $component): bool => $component instanceof ThemeSelect,
    );
    throw_unless($select instanceof ThemeSelect, RuntimeException::class, 'Site edit must offer the theme select.');

    expect((string) $select->getOptionLabel())
        ->toContain('themes/harbour.png', 'width="20" height="20"', 'Harbour')
        ->and($select->isHtmlAllowed())->toBeTrue();
});

it('keeps Save in view on a long form, but not on the page editor, and only while Capell serves the request', function (): void {
    BasePage::stickyFormActions(false);
    CapellAdminPlugin::make()->boot(Panel::make()->id('save-in-view'));

    expect(EditUser::$formActionsAreSticky)->toBeTrue()
        ->and(EditPage::$formActionsAreSticky)->toBeFalse();

    $html = Livewire::test(EditSite::class, ['record' => Site::factory()->createOne()->getRouteKey()])->assertSuccessful()->html();

    expect($html)->toMatch('/x-data="filamentActionsSchemaComponent\\(\\)".*?wire:target="save"/s')
        // The test request has ended, so another panel in this process has its own setting back.
        ->and(BasePage::$formActionsAreSticky)->toBeFalse();
});

it('puts a lone red action in the More menu instead of at the top', function (): void {
    $page = new ListSites;

    $header = ArrangeHeaderActions::run([Action::make('delete')->color('danger')->livewire($page)], $page);

    expect($header)->toHaveCount(1)
        ->and($header[0])->toBeInstanceOf(ActionGroup::class)
        ->and(ArrangeHeaderActions::run([Action::make('import')->livewire($page)], $page)[0])->toBeInstanceOf(Action::class);
});
