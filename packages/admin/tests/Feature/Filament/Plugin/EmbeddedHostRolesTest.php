<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\Models\HostMember;
use Acme\HostPanel\Models\Shop\Order;
use Acme\HostPanel\Policies\Shop\OrderPolicy;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Admin\Filament\Pages\PeoplePage;
use Capell\Admin\Filament\Pages\RecentlyDeletedPage;
use Capell\Admin\Filament\Pages\SettingsListPage;
use Capell\Admin\Filament\Pages\SitemapPage;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\PageUrls\PageUrlResource;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Tests\Support\HostPanelTestCase;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\HostUserType;
use Filament\Pages\Page as FilamentPage;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Gate;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;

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
        $this->actingAs(match ($who) {
            'administrator' => $this->withCapellRole(RoleTemplate::Administrator, $site),
            'administrator everywhere' => $this->withCapellRole(RoleTemplate::Administrator, null),
            'editor' => $this->withCapellRole(RoleTemplate::Editor, $site),
            'author' => $this->withCapellRole(RoleTemplate::Author, $site),
            'host admin' => $this->withHostRole('admin'),
            'host editor' => $this->withHostRole('editor'),
            default => $this->member(),
        });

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

    /** @return array<class-string, int> */
    private function answers(): array
    {
        return array_map(fn (string $address): int => $this->get($address)->baseResponse->getStatusCode(), $this->screens());
    }
}
