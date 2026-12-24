<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Pages;

use Acme\HostPanel\HostPanelProvider;
use Acme\HostPanel\Models\HostMember;
use Capell\Admin\Actions\Embedded\ChangeCapellRoleAction;
use Capell\Admin\Actions\Embedded\GiveCapellRoleAction;
use Capell\Admin\Actions\Embedded\SwitchDeveloperToolsAction;
use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Data\SitePermissions\SyncSitePermissionsData;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\PeoplePage;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Admin\Tests\Support\HostPanelTestCase;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\HostUserType;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/** Capell's own roles are given and taken away here, and the application's roles are never touched. */
final class PeoplePageTest extends HostPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('backoffice');
    }

    public function test_the_owner_gives_changes_and_takes_away_a_role(): void
    {
        $site = Site::factory()->createOne();
        $this->withHostRole('editor');
        $newcomer = $this->member('Robin Newcomer');
        $owner = $this->owner();
        $before = $this->hostRoleTables();
        $this->actingAs($owner);

        Livewire::test(PeoplePage::class)
            ->callAction('giveRole', ['person' => $newcomer->getKey(), 'role' => RolePreset::Author->value, 'site' => $site->getKey()])
            ->assertHasNoActionErrors()
            ->assertSee('Robin Newcomer');
        $given = $this->rolesOf($newcomer)->sole();
        $this->assertSame([RoleTemplate::Author, $site->getKey()], [$given->template, $given->site_id]);

        Livewire::test(PeoplePage::class)->callTableAction('changeRole', $given, ['role' => RolePreset::Editor->value])->assertHasNoTableActionErrors();
        $changed = $this->rolesOf($newcomer)->sole();
        $this->assertSame([RoleTemplate::Editor, $site->getKey()], [$changed->template, $changed->site_id]);

        Livewire::test(PeoplePage::class)->callTableAction('developerTools', $changed);
        $this->assertTrue(DeveloperTools::switchedOnFor($newcomer->refresh()));

        Livewire::test(PeoplePage::class)->callTableAction('takeAway', $changed);
        $this->assertTrue($this->rolesOf($newcomer)->isEmpty());
        $this->assertSame($before, $this->hostRoleTables());
        $this->assertFalse(DeveloperTools::switchedOnFor($newcomer->refresh()));
        $this->nextRequestAs($newcomer);
        $this->get(ExtensionsPage::getUrl(panel: 'backoffice'))->assertForbidden();
    }

    public function test_developer_tools_stay_on_while_another_role_is_held(): void
    {
        [$first, $second] = Site::factory()->count(2)->create()->all();
        $owner = $this->owner();
        $person = $this->withCapellRole(RoleTemplate::Editor, $first);
        resolve(UserAccess::class)->assignOnSite($person, $second, RoleTemplate::Author->value);
        $person->forceFill([DeveloperTools::COLUMN => true])->save();
        $roles = $this->rolesOf($person);

        ChangeCapellRoleAction::run($owner, $roles->firstOrFail(), RolePreset::Author);
        ChangeCapellRoleAction::run($owner, $this->rolesOf($person)->firstOrFail(), null);
        $this->assertTrue(DeveloperTools::switchedOnFor($person->refresh()));

        ChangeCapellRoleAction::run($owner, $this->rolesOf($person)->sole(), null);
        $this->assertFalse(DeveloperTools::switchedOnFor($person->refresh()));
    }

    public function test_a_role_on_a_deleted_site_can_only_be_taken_away(): void
    {
        $site = Site::factory()->createOne();
        $person = $this->withCapellRole(RoleTemplate::Author, $site);
        $owner = $this->owner();
        $site->delete();
        $held = $this->rolesOf($person)->sole();
        $this->actingAs($owner);

        foreach ([RolePreset::Editor, RolePreset::Author] as $role) {
            $this->assertRefused(static fn () => ChangeCapellRoleAction::run($owner, $held, $role));
            $this->assertSame([[RoleTemplate::Author, $site->getKey()]], $this->rolesOf($person)->map(static fn (RoleAssignment $row): array => [$row->template, $row->site_id])->all());
        }

        Livewire::test(PeoplePage::class)
            ->assertTableActionHidden('changeRole', $held)
            ->assertTableActionVisible('takeAway', $held)
            ->callTableAction('takeAway', $held);
        $this->assertTrue($this->rolesOf($person)->isEmpty());
    }

    public function test_somebody_left_with_developer_tools_only_is_still_listed(): void
    {
        $site = Site::factory()->createOne();
        $person = $this->withCapellRole(RoleTemplate::Editor, $site, 'Morgan Leftover');
        $person->forceFill([DeveloperTools::COLUMN => true])->save();
        $this->actingAs($this->owner());
        Livewire::test(PeoplePage::class)->assertDontSee(__('capell-admin::people.tools_only'));

        $site->forceDelete();
        $this->assertTrue($this->rolesOf($person)->isEmpty());

        Livewire::test(PeoplePage::class)
            ->assertSee(__('capell-admin::people.tools_only'))
            ->assertSee('Morgan Leftover')
            ->callAction('hideDeveloperTools', arguments: ['person' => $person->getKey()])
            ->assertDontSee('Morgan Leftover');
        $this->assertFalse(DeveloperTools::switchedOnFor($person->refresh()));

        $person->forceFill([DeveloperTools::COLUMN => true])->save();
        $this->nextRequestAs($this->withCapellRole(RoleTemplate::Administrator, Site::factory()->createOne()));
        Livewire::test(PeoplePage::class)->assertDontSee('Morgan Leftover');
    }

    public function test_a_role_of_another_kind_of_account_is_left_out(): void
    {
        $owner = $this->owner();
        $person = $this->withCapellRole(RoleTemplate::Author, Site::factory()->createOne());
        $own = $this->rolesOf($person)->sole();
        $other = $own->replicate();
        $other->forceFill(['assignable_type' => 'App\\Models\\Customer'])->save();
        $this->actingAs($owner);

        Livewire::test(PeoplePage::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$other]);
        $this->assertRefused(static fn () => ChangeCapellRoleAction::run($owner, $other, RolePreset::Editor));
        $this->assertModelExists($other);
    }

    public function test_a_search_finds_somebody_with_a_role_among_many_accounts_without_one(): void
    {
        foreach (range(1, 60) as $number) {
            $this->member('Anna Customer ' . $number);
        }

        $colleague = $this->withCapellRole(RoleTemplate::Author, Site::factory()->createOne(), 'Anna Colleague');
        $this->actingAs($this->owner());

        Livewire::test(PeoplePage::class)
            ->searchTable('anna')
            ->assertCanSeeTableRecords($this->rolesOf($colleague))
            ->assertCountTableRecords(1);
    }

    public function test_the_owner_gives_a_role_on_every_site(): void
    {
        $newcomer = $this->member();
        $this->actingAs($this->owner());

        Livewire::test(PeoplePage::class)
            ->callAction('giveRole', ['person' => $newcomer->getKey(), 'role' => RolePreset::Administrator->value, 'site' => 'every'])
            ->assertHasNoActionErrors();

        $this->assertNull($this->rolesOf($newcomer)->sole()->site_id);
    }

    public function test_nobody_changes_their_own_role_or_developer_tools(): void
    {
        $owner = $this->owner();
        $own = $this->rolesOf($owner)->sole();
        $this->actingAs($owner);

        Livewire::test(PeoplePage::class)
            ->assertTableActionHidden('changeRole', $own)
            ->assertTableActionHidden('takeAway', $own)
            ->assertTableActionHidden('developerTools', $own);

        $this->assertRefused(static fn () => ChangeCapellRoleAction::run($owner, $own, null));
        $this->assertRefused(static fn () => SwitchDeveloperToolsAction::run($owner, $owner, false));
        $this->assertRefused(static fn () => GiveCapellRoleAction::run($owner, $owner, RolePreset::Author, null));
    }

    public function test_an_administrator_manages_the_people_of_their_own_sites_only(): void
    {
        [$own, $other] = Site::factory()->count(2)->create()->all();
        $administrator = $this->withCapellRole(RoleTemplate::Administrator, $own);
        $colleague = $this->withCapellRole(RoleTemplate::Author, $own, 'Kim Colleague');
        $stranger = $this->withCapellRole(RoleTemplate::Author, $other, 'Sam Elsewhere');
        $everywhere = $this->withCapellRole(RoleTemplate::Editor, null, 'Alex Everywhere');
        $noRole = $this->member('Lee Unknown');
        $this->actingAs($administrator);

        Livewire::test(PeoplePage::class)
            ->assertSee('Kim Colleague')
            ->assertDontSee('Sam Elsewhere')
            ->assertDontSee('Alex Everywhere')
            ->callAction('giveRole', ['person' => $colleague->getKey(), 'role' => RolePreset::Editor->value, 'site' => $own->getKey()])
            ->assertHasNoActionErrors();
        $this->assertCount(2, $this->rolesOf($colleague));

        // Not on another site, not on every site, and nobody who does not work on their site already.
        foreach ([[$colleague, $other], [$colleague, null], [$stranger, $own], [$noRole, $own]] as [$person, $site]) {
            $this->assertRefused(static fn () => GiveCapellRoleAction::run($administrator, $person, RolePreset::Author, $site));
        }

        $this->assertRefused(fn () => ChangeCapellRoleAction::run($administrator, $this->rolesOf($everywhere)->sole(), null));
        $this->assertRefused(fn () => ChangeCapellRoleAction::run($administrator, $this->rolesOf($stranger)->sole(), RolePreset::Editor));
        $this->assertRefused(static fn () => SwitchDeveloperToolsAction::run($administrator, $colleague, true));
        $this->assertFalse(DeveloperTools::switchedOnFor($colleague->refresh()));
    }

    /** A made-up person or site in the form's own request gives nothing. */
    public function test_a_choice_the_form_did_not_offer_is_refused(): void
    {
        [$own, $other] = Site::factory()->count(2)->create()->all();
        $colleague = $this->withCapellRole(RoleTemplate::Author, $own);
        $noRole = $this->member();
        $this->actingAs($this->withCapellRole(RoleTemplate::Administrator, $own));

        foreach ([[$noRole, $own->getKey()], [$colleague, $other->getKey()], [$colleague, 'every']] as [$person, $site]) {
            Livewire::test(PeoplePage::class)->callAction('giveRole', ['person' => $person->getKey(), 'role' => RolePreset::Editor->value, 'site' => $site]);
        }

        $this->assertSame([RoleTemplate::Author], $this->rolesOf($colleague)->pluck('template')->all());
        $this->assertTrue($this->rolesOf($noRole)->isEmpty());
    }

    /** The site's own "Manage permissions" works on role records, which here are the application's. */
    public function test_a_sites_screen_leads_here_and_never_to_the_applications_roles(): void
    {
        $site = Site::factory()->withTranslations()->createOne();
        $owner = $this->owner();
        $member = $this->withHostRole('editor');
        $before = $this->hostRoleTables();
        $this->actingAs($owner);

        Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
            ->assertActionHidden('manage_site_permissions')
            ->assertActionVisible('capellPeople');
        $this->assertRefused(static fn () => SyncSitePermissionsAction::make()->review($owner, $site, SyncSitePermissionsData::fromArray(['assignments' => [['user_id' => $member->getKey(), 'role_ids' => []]]])));
        $this->assertSame($before, $this->hostRoleTables());
    }

    public function test_the_menu_holds_what_each_person_uses_and_nothing_for_anybody_else(): void
    {
        $site = Site::factory()->createOne();
        $pages = PageResource::getUrl('index', panel: 'backoffice');
        $people = PeoplePage::getUrl(panel: 'backoffice');

        $this->actingAs($this->withCapellRole(RoleTemplate::Author, $site));
        $this->get('/backoffice')->assertOk()->assertSee(HostPanelProvider::GROUP)->assertSee($pages)->assertDontSee($people);
        $this->nextRequestAs($this->withCapellRole(RoleTemplate::Administrator, $site));
        $this->get('/backoffice')->assertOk()->assertSee($pages)->assertSee($people);
        $this->nextRequestAs($this->withHostRole('admin'));
        $this->get('/backoffice')->assertOk()->assertDontSee(HostPanelProvider::GROUP)->assertDontSee($pages);
    }

    public function test_the_bell_is_there_for_the_people_who_use_capell(): void
    {
        // The table Laravel's notifications:table migration creates, which capell:install adds to an app.
        Schema::create('notifications', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->json('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        NotificationBell::forget();
        $site = Site::factory()->createOne();
        $panel = $this->backoffice();

        $this->actingAs($this->withCapellRole(RoleTemplate::Author, $site));
        $this->assertTrue($panel->hasDatabaseNotifications());
        $this->get('/backoffice')->assertOk()->assertSee('fi-topbar-database-notifications-btn', false);

        $this->actingAs($this->withHostRole('admin'));
        $this->assertFalse($panel->hasDatabaseNotifications());
    }

    public function test_somebody_with_every_site_goes_back_from_one_site_to_all(): void
    {
        [$first, $second] = Site::factory()->count(2)->withTranslations()->create()->all();
        $list = PageResource::getUrl('index', panel: 'backoffice');
        $everySite = 'data-capell-every-site';

        $this->actingAs($this->withCapellRole(RoleTemplate::Editor, null));
        $this->get($list . '?site=' . $first->getKey())->assertOk()->assertSee($everySite, false);
        $this->assertSame($first->getKey(), session('capell.current_site_id'));
        $this->get($list . '?site=all')->assertOk()->assertDontSee($everySite, false);
        $this->assertNull(session('capell.current_site_id'));

        // One site at a time for somebody whose role is given site by site.
        $this->actingAs($this->withCapellRole(RoleTemplate::Editor, $second));
        $this->get($list . '?site=all')->assertOk()->assertDontSee($everySite, false);
        $this->assertSame($second->getKey(), session('capell.current_site_id'));
    }

    /** The test's application keeps the menu it built for the person before; a real next request builds its own. */
    private function nextRequestAs(HostMember $person): void
    {
        $this->app->forgetScopedInstances();
        $this->actingAs($person);
    }

    /** @param  Closure(): mixed  $change */
    private function assertRefused(Closure $change): void
    {
        $roles = RoleAssignment::query()->orderBy('id')->get()->toArray();

        try {
            $change();
            $this->fail('This should have been refused.');
        } catch (AuthorizationException) {
            $this->assertSame($roles, RoleAssignment::query()->orderBy('id')->get()->toArray());
        }
    }

    /** @return Collection<int, RoleAssignment> */
    private function rolesOf(HostMember $person): Collection
    {
        return RoleAssignment::query()
            ->whereIn('assignable_type', HostUserType::namesFor($person))
            ->where('assignable_id', (string) $person->getKey())
            ->get();
    }
}
