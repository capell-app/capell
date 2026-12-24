<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\HostDashboard;
use Acme\HostPanel\HostNavigationGroup;
use Acme\HostPanel\HostPanelProvider;
use Acme\HostPanel\HostRotaPage;
use Acme\HostPanel\HostUserResource;
use Acme\HostPanel\HostUserResource\ListHostUsers;
use Acme\HostPanel\VendorOwnItemsPage;
use Acme\HostPanel\VendorToolsPage;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Support\Navigation\EmbeddedNavigationManager;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Admin\Tests\Fixtures\Search\FailingIconScreen;
use Capell\Admin\Tests\Fixtures\Search\FailingParentScreen;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Tests\Fixtures\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Filament\Panel;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use LogicException;
use Override;
use ReflectionClass;
use ReflectionMethod;
use Spatie\Permission\Models\Role;

/**
 * A host adds Capell to its own panel with CapellAdminPlugin::make()->embedded(). The panel keeps the
 * host's brand, sign-in page, dashboard, navigation and table defaults; Capell's screens sit under one
 * group and answer to Capell's own role store.
 */
final class EmbeddedAdminPluginTest extends AdminTestCase
{
    public function test_the_host_panel_keeps_its_brand_and_its_own_sign_in_page(): void
    {
        $this->assertSame(HostPanelProvider::BRAND, $this->hostPanel()->getBrandName());

        $this->get('/backoffice/login')
            ->assertOk()
            ->assertSee(HostPanelProvider::BRAND)
            ->assertDontSee('/backoffice/sign-in-link/request', false)
            ->assertDontSee('capell-admin', false);
        $this->get('/backoffice/sign-in-link/request')->assertNotFound();
    }

    public function test_the_host_dashboard_stays_and_gains_no_capell_widgets(): void
    {
        $panel = $this->hostPanel();
        $widgets = array_map(
            static fn (string|WidgetConfiguration $widget): string => is_string($widget) ? $widget : $widget->widget,
            $panel->getWidgets(),
        );

        $this->assertContains(HostDashboard::class, $panel->getPages());
        $this->assertSame([], array_values(array_filter($panel->getPages(), static fn (string $page): bool => is_a($page, CapellDashboard::class, true))));
        $this->assertSame([], array_values(array_filter($widgets, static fn (string $widget): bool => str_starts_with($widget, 'Capell\\'))));

        $this->actingAs($this->hostUser(RoleTemplate::Administrator))
            ->get('/backoffice')
            ->assertOk()
            ->assertSee(HostDashboard::HEADING);
    }

    public function test_the_host_does_not_get_capell_users_or_roles_screens(): void
    {
        $resources = $this->hostPanel()->getResources();

        $this->assertContains(HostUserResource::class, $resources);
        $this->assertContains(PageResource::class, $resources);
        $this->assertNotContains(UserResource::class, $resources);
        $this->assertNotContains(RoleResource::class, $resources);
    }

    public function test_capell_table_defaults_leave_the_host_tables_alone(): void
    {
        $this->actingAs($this->hostUser(RoleTemplate::Administrator));
        // Serving a panel page boots the panel and its plugins, as on a real request.
        $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))->assertOk();

        $hostTable = Livewire::test(ListHostUsers::class)->instance()->getTable();
        $capellTable = Livewire::test(ListPages::class)->instance()->getTable();

        $this->assertNull($hostTable->getDefaultSortColumn());
        $this->assertNull($hostTable->getDefaultSortQuery());
        $this->assertNotNull($capellTable->getDefaultSortColumn() ?? $capellTable->getDefaultSortQuery());
        $this->assertSame('M j, Y H:i:s', $hostTable->getDefaultDateTimeDisplayFormat());
        $this->assertSame('j M Y, H:i', $capellTable->getDefaultDateTimeDisplayFormat());
    }

    public function test_capell_screens_are_listed_under_one_group_and_the_host_navigation_is_unchanged(): void
    {
        $this->actingAs($this->developer($this->hostUser(RoleTemplate::Administrator)));
        $this->get('/backoffice')->assertOk();

        $groups = collect($this->hostPanel()->getNavigation())
            ->mapWithKeys(fn (NavigationGroup $group): array => [$this->text($group->getLabel()) => collect($group->getItems())
                ->map(fn (NavigationItem $item): string => $this->text($item->getLabel()))
                ->values()
                ->all()]);

        $this->assertSame(
            [
                __('capell-admin::navigation.pages'),
                __('capell-admin::navigation.media'),
                __('capell-admin::navigation.site_admin_metrics'),
                __('capell-admin::navigation.settings'),
                __('capell-admin::navigation.sites'),
                __('capell-admin::people.navigation_label'),
                __('capell-admin::navigation.extensions'),
                __('capell-admin::navigation.site_health'),
                __('capell-admin::generic.recently_deleted'),
            ],
            $groups->get(HostPanelProvider::GROUP),
        );
        $this->assertSame([HostUserResource::LABEL], $groups->get(HostUserResource::GROUP));
        // The host's dashboard (ungrouped), the host's group and Capell's group: none of Capell's own groups.
        $this->assertEqualsCanonicalizing(['', HostUserResource::GROUP, HostPanelProvider::GROUP], $groups->keys()->all());
    }

    /** A package page from outside Capell's namespace is hidden too, and the host's own plain page is not. */
    public function test_the_hosts_own_page_stays_in_the_menu_when_a_package_page_is_registered(): void
    {
        $panel = $this->hostPanel()->pages([HostRotaPage::class, VendorToolsPage::class, VendorOwnItemsPage::class]);
        $this->actingAs($this->hostUser(RoleTemplate::Administrator));
        CapellAdmin::registerExtensionPage('vendor/tools', VendorToolsPage::class);
        CapellAdmin::registerExtensionPage('vendor/tools', VendorOwnItemsPage::class);
        // Serving a page boots the panel, which wraps the host's navigation manager.
        $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))
            ->assertOk()
            ->assertSee(HostRotaPage::LABEL)
            ->assertDontSee('Vendor Tools Page')
            ->assertDontSee('Vendor Own Items Page');

        $this->assertInstanceOf(EmbeddedNavigationManager::class, resolve(NavigationManager::class));
        $this->assertContains(VendorToolsPage::class, $panel->getPages());
    }

    public function test_a_capell_screen_whose_menu_entry_fails_leaves_the_host_menu_as_it_is(): void
    {
        $this->hostPanel()->pages([FailingParentScreen::class]);
        $this->actingAs($this->hostUser(RoleTemplate::Administrator));

        $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))
            ->assertOk()
            ->assertSee(HostUserResource::LABEL)
            ->assertSee(HostPanelProvider::GROUP);
    }

    public function test_a_capell_screen_whose_icon_fails_leaves_the_rest_of_capells_group(): void
    {
        $this->hostPanel()->pages([FailingIconScreen::class]);
        $this->actingAs($this->hostUser(RoleTemplate::Administrator));

        $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))
            ->assertOk()
            ->assertSee(HostUserResource::LABEL)
            ->assertSee(PageResource::getUrl('index', panel: 'backoffice'))
            ->assertDontSee(FailingIconScreen::getUrl(panel: 'backoffice'));
    }

    public function test_capell_screens_answer_to_capells_role_store(): void
    {
        $this->actingAs($this->hostUser(null))
            ->get(PageResource::getUrl('index', panel: 'backoffice'))
            ->assertForbidden();

        $this->actingAs($this->hostUser(RoleTemplate::Author))
            ->get(PageResource::getUrl('index', panel: 'backoffice'))
            ->assertOk();
    }

    public function test_capell_middleware_runs_on_capell_screens_only(): void
    {
        // A lockdown held by someone else shuts Capell's screens, not the host's.
        $lockdown = resolve(LockdownStore::class);
        $lockdown->activateFor($this->hostUser(RoleTemplate::Administrator));

        try {
            $this->actingAs($this->hostUser(RoleTemplate::Author));

            $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))->assertOk();
            $this->get(PageResource::getUrl('index', panel: 'backoffice'))->assertStatus(423);
        } finally {
            $lockdown->deactivate();
        }
    }

    public function test_capell_screens_load_only_the_stylesheet_that_leaves_the_host_panel_alone(): void
    {
        $this->actingAs($this->hostUser(RoleTemplate::Administrator));

        $this->get('/backoffice')->assertOk()
            ->assertDontSee('css/capell-app/admin/', false);
        $this->get(PageResource::getUrl('index', panel: 'backoffice'))->assertOk()
            ->assertSee('css/capell-app/admin/capell-admin.css', false)
            ->assertDontSee('capell-panel.css', false);
    }

    /** In the head, before Livewire starts, and awaited there when the browser moves on without a reload. */
    public function test_the_script_for_capell_forms_loads_before_livewire_on_capell_screens_only(): void
    {
        $this->actingAs($this->hostUser(RoleTemplate::Administrator));
        $script = 'js/capell-admin/keep-newer-state.js';

        $this->get('/backoffice')->assertOk()->assertDontSee($script, false);
        $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))->assertOk()->assertDontSee($script, false);

        $page = Page::factory()->withTranslations()->createOne();
        foreach ([PageResource::getUrl('index', panel: 'backoffice'), PageResource::getUrl('edit', ['record' => $page], panel: 'backoffice')] as $url) {
            $this->get($url)->assertOk()->assertSeeInOrder([$script, '</head>'], false);
        }
    }

    public function test_the_site_switcher_shows_on_capell_screens_only(): void
    {
        Site::factory()->count(2)->create();
        $this->actingAs($this->hostUser(RoleTemplate::Administrator));

        $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))->assertOk()->assertDontSee('data-capell-site-switcher', false);
        $this->get(PageResource::getUrl('index', panel: 'backoffice'))->assertOk()->assertSee('data-capell-site-switcher', false);
    }

    /** The checklist a host may add to its dashboard answers to the role templates, not the standalone role names. */
    public function test_role_gated_capell_widgets_answer_to_role_templates(): void
    {
        $canSee = function (?RoleTemplate $template): bool {
            $this->actingAs($this->hostUser($template));

            return FirstRunChecklistFilamentWidget::canViewCheck();
        };

        $this->assertTrue($canSee(RoleTemplate::Administrator));
        $this->assertTrue($canSee(RoleTemplate::Editor));
        // Each role adds to the one before it, so Author is the least that sees the checklist.
        $this->assertTrue($canSee(RoleTemplate::Author));
        $this->assertFalse($canSee(null));
    }

    public function test_admin_widgets_show_to_administrators_only(): void
    {
        $adminWidget = new class
        {
            use GatedByRoleAndSettings;

            /** @var list<string> */
            protected static array $rolesConfigKeys = ['administrator', 'super_admin'];

            protected static string $settingsKey = '';
        };

        $canSee = function (?RoleTemplate $template) use ($adminWidget): bool {
            $this->actingAs($this->hostUser($template));

            return $adminWidget::canViewCheck();
        };

        $this->assertTrue($canSee(RoleTemplate::Administrator));
        $this->assertFalse($canSee(RoleTemplate::Editor));
        $this->assertFalse($canSee(RoleTemplate::Author));
    }

    /** Someone given a template on one site sees Capell's group and the checklist on the host's own screens too. */
    public function test_people_with_a_role_on_one_site_see_the_capell_group_on_host_screens(): void
    {
        $this->actingAs($this->siteUser(RoleTemplate::Author));
        $pages = PageResource::getUrl('index', panel: 'backoffice');

        $this->get('/backoffice')->assertOk()->assertSee(HostPanelProvider::GROUP)->assertSee($pages);
        $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))->assertOk()->assertSee(HostPanelProvider::GROUP)->assertSee($pages);
        $this->assertTrue(FirstRunChecklistFilamentWidget::canViewCheck());
    }

    public function test_someone_with_no_template_sees_no_capell_group_on_host_screens(): void
    {
        $this->actingAs($this->hostUser(null));

        $this->get('/backoffice')->assertOk()->assertDontSee(HostPanelProvider::GROUP);
    }

    /** The wrapper skips the parent constructor, so a method Filament adds later must be passed to the host's manager too. */
    public function test_the_navigation_wrapper_overrides_every_public_navigation_manager_method(): void
    {
        $missing = array_values(array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            array_filter(
                new ReflectionClass(NavigationManager::class)->getMethods(ReflectionMethod::IS_PUBLIC),
                static fn (ReflectionMethod $method): bool => ! $method->isConstructor()
                    && new ReflectionMethod(EmbeddedNavigationManager::class, $method->getName())->getDeclaringClass()->getName() !== EmbeddedNavigationManager::class,
            ),
        ));

        $this->assertSame([], $missing);
    }

    public function test_the_capell_group_is_named_by_the_host_then_by_config_then_content(): void
    {
        $this->assertSame('Website', CapellAdminPlugin::make()->embedded('Website')->getEmbeddedNavigationGroup());
        $this->assertSame(__('capell-admin::navigation.group_embedded'), CapellAdminPlugin::make()->embedded()->getEmbeddedNavigationGroup());

        config(['capell-admin.embedded.navigation_group' => 'Public site']);

        $this->assertSame('Public site', CapellAdminPlugin::make()->embedded()->getEmbeddedNavigationGroup());
        $this->assertSame('Website', CapellAdminPlugin::make()->embedded('Website')->getEmbeddedNavigationGroup());
        $this->assertSame(HostNavigationGroup::Website, CapellAdminPlugin::make()->embedded(HostNavigationGroup::Website)->getEmbeddedNavigationGroup());
    }

    /** Capell's own routes belong to the panel Capell was added to, whatever its id is. */
    public function test_capells_own_routes_are_served_by_the_host_panel(): void
    {
        $this->assertSame([], resolve(InstalledPanelRuntime::class)->refusedRoutes());
        $this->get(route('capell-admin.agent.tools'))->assertRedirect('/backoffice/login');
        $this->getJson(route('capell-admin.api.page-tree'))->assertUnauthorized();

        $page = Page::factory()->createOne();
        $this->actingAs($this->hostUser(RoleTemplate::Administrator))
            ->getJson(route('capell-admin.api.page-tree', ['site_id' => $page->site_id]))
            ->assertOk()
            ->assertSee('backoffice');
        $this->getJson(route('capell-admin.agent.tools'))->assertOk();
    }

    /** A panel looked up by a fixed id is missing where the application's panel has another one. */
    public function test_no_code_looks_the_panel_up_by_a_fixed_id(): void
    {
        $fixed = [];
        foreach (File::directories(dirname(__DIR__, 5)) as $package) {
            foreach (is_dir($package . '/src') ? File::allFiles($package . '/src') : [] as $file) {
                if (preg_match("/FilamentPanels::get\('admin'|getPanel\('admin'|panel: 'admin'|['\"]filament\.admin\./", (string) $file->getContents()) === 1) {
                    $fixed[] = basename((string) $package) . '/' . $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $fixed);
    }

    public function test_embedded_needs_the_embedded_install_mode(): void
    {
        config(['capell.install.mode' => 'standalone']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('CAPELL_PANEL_MODE=embedded');

        CapellAdminPlugin::make()->embedded()->register(Panel::make()->id('elsewhere')->path('elsewhere'));
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values(array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class ? HostPanelProvider::class : $provider,
            parent::getPackageProviders($app),
        ));
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        HostPanelProvider::$embedded = true;
        $app->make(Repository::class)->set('capell.install.mode', 'embedded');

        parent::getEnvironmentSetUp($app);
    }

    private function hostPanel(): Panel
    {
        $panel = Filament::getPanel('backoffice');
        $this->assertInstanceOf(Panel::class, $panel);

        return $panel;
    }

    private function text(string|Htmlable|null $label): string
    {
        return $label instanceof Htmlable ? $label->toHtml() : (string) $label;
    }

    /** The account with "Show developer tools" switched on, which carries the screens every site shares. */
    private function developer(Authenticatable $user): Authenticatable
    {
        $this->assertInstanceOf(User::class, $user);
        $user->forceFill([DeveloperTools::COLUMN => true])->save();

        return $user;
    }

    /** A host account holding the template on one site only, as `assignOnSite()` gives it. */
    private function siteUser(RoleTemplate $template): Authenticatable
    {
        $user = $this->hostUser(null);
        resolve(UserAccess::class)->assignOnSite($user, Site::query()->firstOrFail(), $template->value);

        return $user;
    }

    /** A host account the host lets into its panel with its own role, holding the given Capell templates. */
    private function hostUser(?RoleTemplate ...$templates): Authenticatable
    {
        $user = User::factory()->createOne();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        if (! Site::query()->exists()) {
            Site::factory()->createOne();
        }

        foreach (array_filter($templates) as $template) {
            resolve(UserAccess::class)->assignGlobally($user, $template->value);
        }

        return $user;
    }
}
