<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Permissions;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\Livewire\LivewireSiteScope;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Admin\Tests\Support\PostsLivewireUpdates;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Publishing\PublishSentinel;
use Illuminate\Http\Request;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Capell's own panel, in an ordinary install that keeps roles per site. */
final class SiteRolesInLivewireUpdatesTest extends AdminTestCase
{
    use PostsLivewireUpdates;

    protected function setUp(): void
    {
        parent::setUp();
        config(['permission.teams' => true]);
        resolve(PermissionRegistrar::class)->teams = true;
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
        resolve(PermissionRegistrar::class)->teams = false;
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['permission.teams' => false]);
        parent::tearDown();
    }

    public function test_publishing_pages_together_changes_only_those_of_the_chosen_site(): void
    {
        [$outside, $first, $second] = $this->pages(3);
        $this->actingAs($this->person(['editor' => [$first->site, $second->site]]));
        $list = $this->snapshotOf(ListPages::class, PageResource::getUrl('index', ['site' => $second->site_id], panel: 'admin'));
        $context = ['table' => true, 'bulk' => true];

        $this->update([[
            'snapshot' => $list,
            'updates' => ['selectedTableRecords' => array_map(static fn (Page $page): string => (string) $page->getKey(), [$outside, $first, $second])],
            'calls' => [
                ['path' => '', 'method' => 'mountAction', 'params' => ['bulk-publish-pages', [], $context]],
                ['path' => '', 'method' => 'callMountedAction', 'params' => []],
            ],
        ]])->assertOk();

        $this->assertFalse($second->refresh()->isPending());
        $this->assertTrue($first->refresh()->isPending());
        $this->assertTrue($outside->refresh()->isPending());
        $this->assertNull(resolve(PermissionRegistrar::class)->getPermissionsTeamId());
    }

    /** Spatie keeps the roles it read on the person, so those of one screen's site must not answer for the next. */
    public function test_each_screen_in_an_update_is_answered_from_the_roles_of_its_own_site(): void
    {
        [$edited, $written] = $this->pages(2);
        $person = $this->person(['editor' => [$edited->site], 'author' => [$written->site]]);
        $this->actingAs($person);
        $scope = resolve(LivewireSiteScope::class);
        $handled = request();
        $roles = static fn (): array => $person->getRoleNames()->all();

        $scope->hold(Request::create('/admin/pages/1/edit'), $edited->site_id, $person);
        $this->assertSame(['editor'], $roles());
        $scope->hold(Request::create('/admin/pages/2/edit'), $written->site_id, $person);
        $this->assertSame(['author'], $roles());
        $scope->enter('admin/pages/1/edit');
        $this->assertSame(['editor'], $roles());
        $scope->release($handled);
        $this->assertSame([], $roles());
    }

    public function test_the_header_offers_every_site_the_person_has_a_role_on(): void
    {
        [$outside, $first, $second] = $this->pages(3);
        $this->actingAs($this->person(['editor' => [$first->site, $second->site]]));
        $useSite = static fn (Page $page): string => (string) __('capell-admin::generic.use_site_in_admin', ['site' => $page->site->name]);

        $this->get(PageResource::getUrl('index', ['site' => $first->site_id], panel: 'admin'))->assertOk()
            // The header's own switcher; the Tools menu for small screens names the sites as well.
            ->assertSee('data-capell-site-switcher', false)
            ->assertSee($useSite($second))
            ->assertDontSee($useSite($outside));
    }

    /** @return list<Page> one page nobody can see yet on each of so many sites */
    private function pages(int $sites): array
    {
        return array_values(Site::factory()->count($sites)->create()->map(static function (Site $site): Page {
            SiteDomain::factory()->site($site)->default()->createOne(['domain' => 'site-' . $site->getKey() . '.test']);

            return Page::factory()->site($site)->withTranslations()->createOne(['visible_from' => PublishSentinel::draftValue()]);
        })->all());
    }

    /** @param  array<string, list<Site>>  $roles */
    private function person(array $roles): TeamScopedPanelUser
    {
        $person = TeamScopedPanelUser::query()->create(['name' => 'Site person', 'email' => fake()->unique()->safeEmail(), 'password' => 'not-used']);

        foreach ($roles as $name => $sites) {
            $role = Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            $permissions = ['ViewAny:Page', 'View:Page', 'Update:Page', ...($name === 'editor' ? [CapellPermission::PublishPage->name()] : [])];
            $role->givePermissionTo(array_map(static fn (string $permission): PermissionContract => Permission::findOrCreate($permission, 'web'), $permissions));

            foreach ($sites as $site) {
                $person->assignRoleForSite($site, $role);
            }
        }

        return $person;
    }
}
