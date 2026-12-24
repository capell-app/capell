<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\Models\HostMember;
use Acme\HostPanel\Models\Shop\Order;
use Acme\HostPanel\Policies\Shop\OrderPolicy;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Admin\Filament\Pages\PeoplePage;
use Capell\Admin\Filament\Pages\RecentlyDeletedPage;
use Capell\Admin\Filament\Pages\SettingsListPage;
use Capell\Admin\Filament\Pages\SitemapPage;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\PageUrls\PageUrlResource;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Tests\Support\HostPanelTestCase;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Marketplace\Filament\Pages\MarketplaceExtensionDetailPage;
use Capell\Marketplace\Filament\Pages\ThemeExtensionPage;
use Filament\Pages\Page as FilamentPage;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * Capell as a guest in an application that has roles of its own, some with the names Capell uses. The panel is
 * not called "admin". A role in the application gives nothing in Capell, a role in Capell gives nothing in the
 * application, and every Capell screen opens for exactly the people listed here.
 */
final class EmbeddedHostRolesTest extends HostPanelTestCase
{
    /**
     * Which screens each role opens. A screen that is not listed opens for the owner alone, so a new one is closed
     * to everybody else until somebody decides otherwise here.
     *
     * @return Iterator<string, array{string, list<class-string>}>
     */
    public static function people(): Iterator
    {
        $everybodyWrites = [PageResource::class, MediaResource::class, PageUrlResource::class, RedirectResource::class];
        $administrators = [...$everybodyWrites, RecentlyDeletedPage::class, SiteResource::class, SettingsListPage::class, SitemapPage::class, PeoplePage::class];
        yield 'an Administrator of one site' => ['administrator', $administrators];
        yield 'an Administrator of every site' => ['administrator everywhere', $administrators];
        yield 'an Editor' => ['editor', [...$everybodyWrites, RecentlyDeletedPage::class]];
        yield 'an Author' => ['author', $everybodyWrites];
        yield "the application's admin" => ['host admin', []];
        yield "the application's editor" => ['host editor', []];
        yield 'somebody with no role at all' => ['nobody', []];
    }

    /** @param  list<class-string>  $opens */
    #[DataProvider('people')]
    public function test_every_capell_screen_opens_for_the_right_people(string $who, array $opens): void
    {
        $site = Site::factory()->count(2)->withTranslations()->create()->first();
        $this->assertInstanceOf(Site::class, $site);
        $this->actingAs($this->person($who, $site));

        $answers = $this->answers();

        $this->assertSame([], array_diff($opens, array_keys($answers)), 'A screen listed here is not in the panel.');
        $this->assertSame(array_map(static fn (string $screen): int => in_array($screen, $opens, true) ? 200 : 403, array_combine(array_keys($answers), array_keys($answers))), $answers);
    }

    public function test_the_owner_opens_every_capell_screen(): void
    {
        Site::factory()->count(2)->withTranslations()->create();
        $this->actingAs($this->owner());

        // Guided setup is for a new site only, and both sites here have been worked on.
        $this->assertSame([GuidedSetup::class], array_keys(array_filter($this->answers(), static fn (int $status): bool => $status !== 200)));
    }

    /** The application's own rule lets its super admin do everything. With an Author's role in Capell they are an Author. */
    public function test_the_applications_super_admin_does_in_capell_what_their_capell_role_allows(): void
    {
        $site = Site::factory()->createOne();
        $theme = $this->screensAboutOneThing($site)[ThemeExtensionPage::class];
        $person = $this->withHostRole('super_admin');
        resolve(UserAccess::class)->assignOnSite($person, $site, RoleTemplate::Author->value);
        $this->actingAs($person);
        $this->assertTrue(Gate::allows('an ability of the application'));
        $this->assertFalse(ExtensionsPage::canManageExtensions());
        $this->get($theme)->assertForbidden();

        $this->actingAs($this->owner());
        $this->assertTrue(ExtensionsPage::canManageExtensions());
        $this->get($theme)->assertOk();
    }

    public function test_every_screen_left_out_above_is_in_the_list(): void
    {
        $this->assertSame($this->screensWithoutFilamentsCheck(), array_keys($this->screensAboutOneThing(Site::factory()->createOne())));
    }

    /** @param  list<class-string>  $opens */
    #[DataProvider('people')]
    public function test_a_screen_about_one_thing_opens_for_the_right_people(string $who, array $opens): void
    {
        [$site, $elsewhere] = Site::factory()->count(2)->withTranslations()->create()->all();
        $here = $this->screensAboutOneThing($site);
        $there = $this->screensAboutOneThing($elsewhere);
        $this->actingAs($this->person($who, $site));
        $status = fn (string $address): int => $this->get($address)->baseResponse->getStatusCode();

        // Nobody but the owner manages extensions, and nobody opens a picture of a site they do not work on.
        $this->assertSame([
            EditMedia::class => $opens === [] ? 403 : 200,
            MarketplaceExtensionDetailPage::class => 403,
            ThemeExtensionPage::class => 403,
        ], array_map($status, $here));
        $this->assertSame(match (true) {
            $opens === [] => 403,
            $who === 'administrator everywhere' => 200,
            default => 404,
        }, $status($there[EditMedia::class]));
    }

    public function test_the_applications_own_roles_and_models_work_as_they_did_before_capell(): void
    {
        $admin = $this->withHostRole('admin');
        $capellAdministrator = $this->withCapellRole(RoleTemplate::Administrator, null);

        $this->assertSame(HostMember::class, $admin->getMorphClass());
        $this->assertTrue($admin->hasRole('admin'));
        $this->assertFalse($capellAdministrator->hasRole(['admin', 'administrator']));
        $this->assertCount(1, HostMember::query()->role('admin')->get());
        $this->assertSame(Order::class, new Order()->getMorphClass());
        $this->assertInstanceOf(OrderPolicy::class, Gate::getPolicyFor(Order::class));
        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', Order::class));
        $this->assertFalse(Gate::forUser($capellAdministrator)->allows('viewAny', Order::class));
    }

    public function test_a_capell_role_an_earlier_release_stored_still_counts(): void
    {
        $site = Site::factory()->createOne();
        $member = $this->member();
        RoleAssignment::query()->create([
            'assignable_type' => HostUserType::EARLIER_NAME,
            'assignable_id' => (string) $member->getKey(),
            'template' => RoleTemplate::Editor->value,
            'site_id' => $site->getKey(),
        ]);
        $this->actingAs($member);

        $this->get(PageResource::getUrl('index', panel: 'backoffice'))->assertOk();
        // Given again, it is the same role and not a second one.
        resolve(UserAccess::class)->assignOnSite($member, $site, RoleTemplate::Editor->value);
        $this->assertSame(1, RoleAssignment::query()->count());
    }

    public function test_using_every_screen_leaves_the_applications_roles_as_they_were(): void
    {
        Site::factory()->withTranslations()->createOne();
        $this->withHostRole('admin');
        $this->withHostRole('editor');
        $owner = $this->owner();
        $before = $this->hostRoleTables();

        $this->actingAs($owner);
        $this->answers();

        $this->assertSame($before, $this->hostRoleTables());
    }

    /**
     * The screens above are those with an address of their own. Filament asks the record's policy before it shows one of
     * its own create, edit and view pages. Any other screen is in this list, so a new one fails until it is added with
     * an address, and is then opened as everybody below.
     *
     * @return array<class-string, string> page => example address
     */
    private function screensAboutOneThing(Site $site): array
    {
        // The theme screen answers "not found" for a theme that is not there, whoever asks.
        CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(
            name: 'acme/example-theme',
            surfaces: ['frontend'],
            overrides: ['displayName' => 'Example', 'kind' => 'theme', 'themeKey' => 'example'],
        )));
        $page = Page::factory()->site($site)->withTranslations()->createOne();
        $picture = Media::factory()->createOne(['model_type' => $page->getMorphClass(), 'model_id' => $page->getKey()]);

        return [
            EditMedia::class => MediaResource::getUrl('edit', ['record' => $picture], panel: 'backoffice'),
            MarketplaceExtensionDetailPage::class => MarketplaceExtensionDetailPage::getUrl(['slug' => 'example'], panel: 'backoffice'),
            ThemeExtensionPage::class => ThemeExtensionPage::getUrl(['themeKey' => 'example'], panel: 'backoffice'),
        ];
    }

    /** @return array<class-string, string> every Capell screen of the panel that has an address of its own */
    private function screens(): array
    {
        $panel = $this->backoffice();
        $screens = [];

        foreach ($panel->getPages() as $page) {
            // A page about one extension or one job has no address without it.
            if (is_subclass_of($page, FilamentPage::class) && CapellScreen::isCapellClass($page) && ! str_contains($page::getSlug(), '{')) {
                $screens[$page] = $page::getUrl(panel: 'backoffice');
            }
        }

        foreach ($panel->getResources() as $resource) {
            if (is_subclass_of($resource, Resource::class) && CapellScreen::isCapellClass($resource) && $resource::hasPage('index')) {
                $screens[$resource] = $resource::getUrl('index', panel: 'backoffice');
            }
        }

        return $screens;
    }

    private function person(string $who, Site $site): HostMember
    {
        return match ($who) {
            'administrator' => $this->withCapellRole(RoleTemplate::Administrator, $site),
            'administrator everywhere' => $this->withCapellRole(RoleTemplate::Administrator, null),
            'editor' => $this->withCapellRole(RoleTemplate::Editor, $site),
            'author' => $this->withCapellRole(RoleTemplate::Author, $site),
            'host admin' => $this->withHostRole('admin'),
            'host editor' => $this->withHostRole('editor'),
            default => $this->member(),
        };
    }

    /** @return list<class-string> */
    private function screensWithoutFilamentsCheck(): array
    {
        $panel = $this->backoffice();
        $left = [];

        foreach ($panel->getPages() as $page) {
            if (is_subclass_of($page, FilamentPage::class) && CapellScreen::isCapellClass($page) && str_contains($page::getSlug(), '{')) {
                $left[] = $page;
            }
        }

        foreach ($panel->getResources() as $resource) {
            if (! CapellScreen::isCapellClass($resource)) {
                continue;
            }

            foreach (Arr::except($resource::getPages(), 'index') as $registration) {
                $page = $registration->getPage();

                if (! $this->filamentAsksThePolicy($page)) {
                    $left[] = $page;
                }
            }
        }

        sort($left);

        return $left;
    }

    /** @param  class-string  $page */
    private function filamentAsksThePolicy(string $page): bool
    {
        foreach ([CreateRecord::class, EditRecord::class, ViewRecord::class] as $kind) {
            if (is_subclass_of($page, $kind)) {
                return new ReflectionMethod($page, 'authorizeAccess')->getDeclaringClass()->getName() === $kind
                    && $this->startsAsFilamentDoes($page, $kind);
            }
        }

        return false;
    }

    /**
     * Filament's own mount() asks the policy, so a page that replaces it has to call it.
     *
     * @param  class-string  $page
     * @param  class-string  $kind
     */
    private function startsAsFilamentDoes(string $page, string $kind): bool
    {
        for ($mount = new ReflectionMethod($page, 'mount'); $mount->getDeclaringClass()->getName() !== $kind; $mount = new ReflectionMethod((string) get_parent_class($mount->class), 'mount')) {
            $lines = array_slice(file((string) $mount->getFileName()) ?: [], $mount->getStartLine() - 1, $mount->getEndLine() - $mount->getStartLine() + 1);

            if (! str_contains(implode('', $lines), 'parent::mount(')) {
                return false;
            }
        }

        return true;
    }

    /** @return array<class-string, int> */
    private function answers(): array
    {
        return array_map(fn (string $address): int => $this->get($address)->baseResponse->getStatusCode(), $this->screens());
    }
}
