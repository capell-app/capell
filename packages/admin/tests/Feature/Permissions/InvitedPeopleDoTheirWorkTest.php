<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Actions\Users\AcceptUserInvitationAction;
use Capell\Admin\Actions\Users\ApplyRoleTemplateAction;
use Capell\Admin\Actions\Users\ChangeUserSiteAccessAction;
use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Data\SitePermissions\SyncSitePermissionsData;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Diagnostics\Checks\PeopleCanWorkCheck;
use Capell\Admin\Support\Diagnostics\PeopleSiteHealthReportExtender;
use Capell\Admin\Support\Upgrade\GiveSiteToRolesStoredWithoutOneStep;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Support\Users\PeopleWhoCannotWork;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Admin\Tests\Fixtures\Models\SoftDeletingSitePermissionTestUser as PersonWithBin;
use Capell\Core\Actions\Upgrade\RunUpgradeStepAction;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Upgrade\UpgradeStepStatus;
use Capell\Core\Models\Page;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Publishing\PublishSentinel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses()->group('user');

/*
 * An ordinary install as it comes: site teams are off, and Shield hands nobody the sign-in role by itself.
 * Every step uses the roles Capell creates and the screens an owner uses.
 */
beforeEach(function (): void {
    config([
        'permission.teams' => false,
        'filament-shield.panel_user' => ['enabled' => false, 'name' => 'panel_user'],
        'auth.providers.users.model' => Person::class,
    ]);
    resolve(PermissionRegistrar::class)->teams = false;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();
    Notification::fake();

    $this->site = Site::factory()->withTranslations()->createOne();
    SiteDomain::factory()->site($this->site)->default()->createOne(['domain' => 'harbour.test']);
    $this->draft = Page::factory()->site($this->site)->withTranslations()->createOne(['name' => 'Opening hours', 'visible_from' => PublishSentinel::draftValue()]);
});

afterEach(function (): void {
    auth()->logout();
});

function somebody(string $email = 'avery@example.test'): Person
{
    $person = new Person;
    $person->forceFill(['name' => 'Avery', 'email' => $email, 'password' => 'password'])->save();

    return $person->refresh();
}

function signInOwner(): void
{
    $owner = somebody('owner@example.test');
    $owner->assignGlobalRole('super_admin');

    test()->actingAs($owner->refresh());
}

/** An account in the bin. The application's own User model keeps one from here on. */
function binnedPerson(string $email): Person
{
    if (! Schema::hasColumn('users', 'deleted_at')) {
        Schema::table('users', static fn (Blueprint $table) => $table->softDeletes());
    }

    config(['auth.providers.users.model' => PersonWithBin::class]);

    $person = somebody($email);
    DB::table('users')->where('id', $person->getKey())->update(['deleted_at' => now()]);

    return $person;
}

/** The role as an earlier release stored it when it was given for a site. */
function roleWithoutItsSite(Person $person, string $role): void
{
    DB::table('model_has_roles')->insert([
        'role_id' => Role::query()->where('name', $role)->valueOrFail('id'),
        'model_type' => $person->getMorphClass(),
        'model_id' => $person->getKey(),
        'team_id' => null,
    ]);
}

function roleId(string $role): int
{
    return (int) Role::query()->where('name', $role)->valueOrFail('id');
}

/** @return list<string> "role@site", or "role@account" for one that names no site */
function rolesOf(Person $person): array
{
    return array_values(DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->where('model_id', $person->getKey())->get(['roles.name', 'model_has_roles.team_id'])
        // Sorted here: databases disagree on where a row without a site comes.
        ->sortBy(static fn (object $row): array => [$row->name, (int) $row->team_id])
        ->map(static fn (object $row): string => $row->name . '@' . ($row->team_id ?? 'account'))->all());
}

function upgradeContext(): UpgradeContext
{
    return new UpgradeContext(composerVersions: [], ledgerVersions: [], appliedStepIds: []);
}

/** Signs in as this person, opens the Pages list and the draft, and changes the draft. */
function changesTheDraft(Person $person, Page $draft): void
{
    test()->actingAs($person->refresh());
    test()->get(PageResource::getUrl('index', panel: 'admin'))->assertOk()->assertSee('Opening hours');
    test()->get(PageResource::getUrl('edit', ['record' => $draft], panel: 'admin'))->assertOk();

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->fillForm(['name' => 'Winter opening hours'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($draft->refresh()->name)->toBe('Winter opening hours');
}

it('lets a person the owner invites open and change a page', function (RolePreset $preset): void {
    signInOwner();
    Livewire::test(ListUsers::class)
        ->callAction('inviteUser', ['name' => 'Avery', 'email' => 'avery@example.test', 'preset' => $preset->value, 'site_ids' => []])
        ->assertHasNoActionErrors();

    $person = Person::query()->where('email', 'avery@example.test')->firstOrFail();
    AcceptUserInvitationAction::run('avery@example.test', InvitationPasswordBroker::broker()->createToken($person), 'a-long-password-1');

    expect(rolesOf($person))->toEqualCanonicalizing([$preset->roleName() . '@' . $this->site->getKey(), 'panel_user@account']);
    changesTheDraft($person, $this->draft);
})->with([RolePreset::Author, RolePreset::Editor]);

it('lets a person given their role in code, and let into the admin, open and change a page', function (): void {
    $person = somebody();
    $person->assignRoleForSite($this->site, 'author');
    GrantPanelAccessAction::run($person);

    changesTheDraft($person, $this->draft);
});

it('lets a person sign in once the owner gives them a site from their own page', function (): void {
    $person = somebody();
    roleWithoutItsSite($person, 'author');

    signInOwner();
    Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
        ->callAction('giveSiteAccess', ['site_access' => [['site_id' => $this->site->getKey(), 'role_ids' => [Role::query()->where('name', 'author')->valueOrFail('id')]]]])
        ->assertHasNoActionErrors();

    changesTheDraft($person, $this->draft);
});

/** Gives the role Author on the site from the person's own page in Users, as the signed-in person. */
function givesAuthorFromTheirPage(Person $person): Testable
{
    return Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
        ->callAction('giveSiteAccess', ['site_access' => [['site_id' => test()->site->getKey(), 'role_ids' => [roleId('author')]]]])
        ->assertHasNoActionErrors();
}

it('lets a person sign in when the owner gives them the role they already hold on the site, and says so', function (): void {
    $person = somebody();
    $person->assignRoleForSite($this->site, 'author');

    signInOwner();
    givesAuthorFromTheirPage($person)->assertNotified('Avery can sign in now');

    expect(rolesOf($person))->toBe(['author@' . $this->site->getKey(), 'panel_user@account']);

    // Asked once more, there is nothing left to do, and the page says that too.
    givesAuthorFromTheirPage($person)->assertNotified('Nothing changed');

    expect(rolesOf($person))->toBe(['author@' . $this->site->getKey(), 'panel_user@account']);
    changesTheDraft($person, $this->draft);
});

it("does not let somebody sign in when a site's administrator may not change them", function (): void {
    $administrator = somebody('administrator@example.test');
    $administrator->assignRoleForSite($this->site, 'administrator');

    $everywhere = somebody('everywhere@example.test');
    $everywhere->assignRoleForSite($this->site, 'author');
    roleWithoutItsSite($everywhere, 'author');

    expect(fn () => GrantUserSiteAccessAction::run($administrator->refresh(), $everywhere, [['site_id' => (int) $this->site->getKey(), 'role_ids' => [roleId('author')]]]))
        ->toThrow(ValidationException::class)
        ->and(rolesOf($everywhere))->toBe(['author@account', 'author@' . $this->site->getKey()]);
});

it("leaves the sign-in of people who are already on the site as it is when the site's permissions form is saved", function (): void {
    $person = somebody();
    $person->assignRoleForSite($this->site, 'author');

    $owner = somebody('owner@example.test');
    $owner->assignGlobalRole('super_admin');

    SyncSitePermissionsAction::run($owner->refresh(), $this->site, SyncSitePermissionsData::fromArray(['assignments' => [
        ['user_id' => $person->getKey(), 'role_ids' => [roleId('author')]],
    ]]));

    expect(rolesOf($person))->toBe(['author@' . $this->site->getKey()]);
});

describe('nobody adds a role to their own account', function (): void {
    beforeEach(function (): void {
        $this->own = Site::factory()->withTranslations()->createOne();
        $this->person = somebody('own@example.test');
        $this->person->assignRoleForSite($this->own, 'administrator');
        $this->person->assignRoleForSite($this->site, 'author');
        GrantPanelAccessAction::run($this->person);
        $this->person->refresh();
        $this->held = rolesOf($this->person);
        test()->actingAs($this->person);
    });

    it('in code or by a request made by hand', function (Closure $give): void {
        expect(fn () => $give($this->person, $this->site))
            ->toThrow(ValidationException::class)
            ->and(rolesOf($this->person))->toBe($this->held);
    })->with([
        'Give a role' => [fn (Person $person, Site $site) => ApplyRoleTemplateAction::run($person, $person, RolePreset::Administrator, $site)],
        'Give site access' => [fn (Person $person, Site $site) => GrantUserSiteAccessAction::run($person, $person, [['site_id' => (int) $site->getKey(), 'role_ids' => [roleId('administrator')]]])],
        'a role they hold there already' => [fn (Person $person, Site $site) => GrantUserSiteAccessAction::run($person, $person, [['site_id' => (int) $site->getKey(), 'role_ids' => [roleId('author')]]])],
        "the site's own permissions form" => [fn (Person $person, Site $site) => SyncSitePermissionsAction::run($person, $site, SyncSitePermissionsData::fromArray(['assignments' => [
            ['user_id' => $person->getKey(), 'role_ids' => [roleId('author'), roleId('administrator')]],
        ]]))],
        'Change role' => [fn (Person $person, Site $site) => ChangeUserSiteAccessAction::run($person, $person, [(int) $site->getKey()], roleId('administrator'))],
        'the action behind Change role' => [fn (Person $person, Site $site) => resolve(SyncSitePermissionsAction::class)->replace($person, $site, $person, [roleId('administrator')])],
    ]);

    it('on the screens', function (): void {
        // An owner can let the Administrators of a site open Users.
        Role::query()->findOrFail(roleId('administrator'))->givePermissionTo(array_map(
            static fn (string $name): PermissionContract => Permission::findOrCreate($name, 'web'),
            ['ViewAny:User', 'View:User', 'Update:User'],
        ));
        test()->actingAs($this->person->refresh());

        Livewire::test(EditUser::class, ['record' => $this->person->getRouteKey()])
            ->assertActionHidden('giveRoleTemplate')
            ->assertActionHidden('giveSiteAccess')
            ->assertDontSee('Change role');

        Livewire::test(EditSite::class, ['record' => $this->site->getRouteKey()])
            ->mountAction('manage_site_permissions')
            ->fillForm(['assignments' => [['user_id' => $this->person->getKey(), 'role_ids' => [roleId('author'), roleId('administrator')]]]])
            ->goToNextWizardStep()
            ->assertHasFormErrors()
            ->assertMountedActionModalSee('You cannot give yourself a role');

        expect(rolesOf($this->person))->toBe($this->held);
    });

    it('and still changes other people there, and gives up a role of their own', function (): void {
        $other = somebody('other@example.test');
        $other->assignRoleForSite($this->site, 'author');

        $sync = resolve(SyncSitePermissionsAction::class);

        $sync->grant($this->person, $this->site, $other, [roleId('editor')]);
        $sync->replace($this->person, $this->site, $this->person, []);

        expect(rolesOf($other))->toBe(['author@' . $this->site->getKey(), 'editor@' . $this->site->getKey(), 'panel_user@account'])
            ->and(rolesOf($this->person))->toBe(array_values(array_diff($this->held, ['author@' . $this->site->getKey()])));
    });

    it('in an application that keeps its own accounts', function (): void {
        config(['capell.install.mode' => 'embedded']);
        app()->forgetInstance(UserAccess::class);
        resolve(UserAccess::class)->assignOnSite($this->person, $this->site, RolePreset::Administrator->value);

        $other = somebody('other@example.test');
        $heldBy = static fn (Person $person): array => RoleAssignment::query()->where('assignable_id', (string) $person->getKey())->pluck('template')->map->value->all();

        $give = function (Person $to): void {
            PermissionTeamContext::run($this->site->getKey(), function () use ($to): void {
                ApplyRoleTemplateAction::run($this->person, $to, RolePreset::Editor, $this->site);
            }, $this->person);
        };
        $give($other);

        expect($heldBy($other))->toBe([RolePreset::Editor->value])
            ->and(function () use ($give): void {
                $give($this->person);
            })
            ->toThrow(ValidationException::class)
            ->and($heldBy($this->person))->toBe([RolePreset::Administrator->value]);
    });

    it('except somebody who looks after every site', function (): void {
        auth()->logout();
        signInOwner();
        $owner = Person::query()->where('email', 'owner@example.test')->firstOrFail();

        ApplyRoleTemplateAction::run($owner, $owner, RolePreset::Editor, $this->site);
        GrantUserSiteAccessAction::run($owner, $owner, [['site_id' => (int) $this->own->getKey(), 'role_ids' => [roleId('author')]]]);

        expect(rolesOf($owner))->toContain('editor@' . $this->site->getKey(), 'author@' . $this->own->getKey());
        Livewire::test(EditUser::class, ['record' => $owner->getRouteKey()])
            ->assertActionVisible('giveRoleTemplate')
            ->assertActionVisible('giveSiteAccess');
    });
});

it('does not let a person sign in for a role that opens nothing in the admin', function (): void {
    $reader = Role::query()->create(['name' => 'members', 'guard_name' => 'web']);
    $reader->givePermissionTo(Permission::findOrCreate('read-the-members-area', 'web'));

    $person = somebody();

    signInOwner();
    Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
        ->callAction('giveSiteAccess', ['site_access' => [['site_id' => $this->site->getKey(), 'role_ids' => [$reader->getKey()]]]])
        ->assertHasNoActionErrors();

    expect(rolesOf($person))->toBe(['members@' . $this->site->getKey()]);
});

it('lets an administrator of the site change what an invited person does there, and nobody with a role for every site', function (): void {
    $administrator = somebody('administrator@example.test');
    $administrator->assignRoleForSite($this->site, 'administrator');

    $invited = somebody('invited@example.test');
    $invited->assignRoleForSite($this->site, 'author');
    GrantPanelAccessAction::run($invited);
    $everywhere = somebody('everywhere@example.test');
    $everywhere->assignRoleForSite($this->site, 'author');
    roleWithoutItsSite($everywhere, 'author');
    $give = function (Person $person) use ($administrator): void {
        GrantUserSiteAccessAction::run($administrator->refresh(), $person, [
            ['site_id' => (int) $this->site->getKey(), 'role_ids' => [(int) Role::query()->where('name', 'editor')->valueOrFail('id')]],
        ]);
    };

    $give($invited);

    expect(rolesOf($invited))->toBe(['author@' . $this->site->getKey(), 'editor@' . $this->site->getKey(), 'panel_user@account'])
        ->and(fn () => $give($everywhere))->toThrow(ValidationException::class)
        ->and(rolesOf($everywhere))->toBe(['author@account', 'author@' . $this->site->getKey()]);
});

describe('on the next upgrade', function (): void {
    it('gives a role stored without its site the only site there is', function (): void {
        $person = somebody();
        roleWithoutItsSite($person, 'author');
        GrantPanelAccessAction::run($person);
        $context = upgradeContext();
        $step = resolve(GiveSiteToRolesStoredWithoutOneStep::class);

        expect($step->run($context))->toBeTrue();

        expect(rolesOf($person))->toEqualCanonicalizing(['author@' . $this->site->getKey(), 'panel_user@account'])
            ->and(implode(' ', $context->takeNotes()))->toContain('1 person')
            ->and($step->run($context))->toBeTrue()
            ->and($context->takeNotes())->toBe([]);
        changesTheDraft($person, $this->draft);
    });

    it('writes in the activity log whom it gave the site, and which site', function (): void {
        $people = [somebody('one@example.test'), somebody('two@example.test')];
        array_map(static fn (Person $person) => roleWithoutItsSite($person, 'author'), $people);
        $untouched = somebody('three@example.test');
        $untouched->assignRoleForSite($this->site, 'author');

        $binned = binnedPerson('binned@example.test');
        roleWithoutItsSite($binned, 'author');
        Activity::query()->delete();

        $context = upgradeContext();
        resolve(GiveSiteToRolesStoredWithoutOneStep::class)->run($context);

        $entries = Activity::query()->orderBy('subject_id')->get();
        expect($entries->pluck('subject_id')->map(static fn (mixed $id): int => (int) $id)->all())->toBe(array_map(static fn (Person $person): int => (int) $person->getKey(), $people))
            ->and($entries->pluck('subject_type')->unique()->all())->toBe([$people[0]->getMorphClass()])
            ->and($entries->pluck('causer_id')->filter()->all())->toBe([])
            ->and($entries->firstOrFail()->description)->toContain($this->site->name)->toContain('Author')
            ->and(implode(' ', $context->takeNotes()))->toContain('2 people')
            // Nobody finds an account in the bin in Users, so it stays as it was.
            ->and(rolesOf($binned))->toBe(['author@account']);
    });

    it('still gives the site where the application keeps no activity log', function (): void {
        $person = somebody();
        roleWithoutItsSite($person, 'author');
        config(['activitylog.activity_model' => (new class extends Activity
        {
            /** @use HasFactory<Factory<Activity>> */
            use HasFactory;

            protected $table = 'no_activity_log';
        })::class]);

        resolve(GiveSiteToRolesStoredWithoutOneStep::class)->run(upgradeContext());

        expect(rolesOf($person))->toBe(['author@' . $this->site->getKey()]);
    });

    it('decides once, on the first upgrade, and leaves a role given for the whole account later as it is', function (): void {
        $step = resolve(GiveSiteToRolesStoredWithoutOneStep::class);

        // Nobody needs mending on the first upgrade, and it is still recorded as done.
        expect(RunUpgradeStepAction::run($step, upgradeContext())->status)->toBe(UpgradeStepStatus::Success->value);

        $person = somebody();
        roleWithoutItsSite($person, 'author');

        expect(RunUpgradeStepAction::run($step, upgradeContext())->status)->toBe(UpgradeStepStatus::Skipped->value)
            ->and(rolesOf($person))->toBe(['author@account']);
    });

    it('changes nobody it cannot be sure about', function (Closure $arrange): void {
        $person = somebody();
        $arrange($person, $this->site);
        $before = rolesOf($person);

        resolve(GiveSiteToRolesStoredWithoutOneStep::class)->run(upgradeContext());

        expect(rolesOf($person))->toBe($before);
    })->with([
        'there are two sites' => [function (Person $person): void {
            Site::factory()->createOne();
            roleWithoutItsSite($person, 'author');
        }],
        'another site is in the bin' => [function (Person $person): void {
            Site::factory()->createOne()->delete();
            roleWithoutItsSite($person, 'author');
        }],
        'another site was deleted for good' => [function (Person $person): void {
            Site::factory()->createOne()->forceDelete();
            roleWithoutItsSite($person, 'author');
        }],
        'somebody still holds a role on a site that is gone, and no activity says so' => [function (Person $person, Site $site): void {
            roleWithoutItsSite($person, 'author');
            DB::table('model_has_roles')->insert([
                'role_id' => Role::query()->where('name', 'editor')->valueOrFail('id'),
                'model_type' => $person->getMorphClass(),
                'model_id' => somebody('gone@example.test')->getKey(),
                'team_id' => (int) $site->getKey() + 1,
            ]);
        }],
        'a role on a site that is gone is stored under the full name of the model' => [function (Person $person, Site $site): void {
            roleWithoutItsSite($person, 'author');
            DB::table('model_has_roles')->insert(['role_id' => roleId('editor'), 'model_type' => Person::class, 'model_id' => somebody('gone@example.test')->getKey(), 'team_id' => (int) $site->getKey() + 1]);
        }],
        'a super admin' => [function (Person $person): void {
            roleWithoutItsSite($person, 'author');
            roleWithoutItsSite($person, 'super_admin');
        }],
        'a role Capell did not create' => [function (Person $person): void {
            Role::query()->create(['name' => 'members', 'guard_name' => 'web']);
            roleWithoutItsSite($person, 'members');
        }],
        'a person who already has a site' => [function (Person $person, Site $site): void {
            $person->assignRoleForSite($site, 'author');
            roleWithoutItsSite($person, 'editor');
        }],
        'a person who worked here before and was taken off the site' => [function (Person $person, Site $site): void {
            roleWithoutItsSite($person, 'author');
            activity()->causedBy($person)->performedOn($site)->log('updated');
        }],
        'a person whose earlier work is stored under the full name of the model' => [function (Person $person, Site $site): void {
            roleWithoutItsSite($person, 'author');
            activity()->causedBy($person)->performedOn($site)->log('updated');
            Activity::query()->where('causer_id', $person->getKey())->update(['causer_type' => Person::class]);
        }],
        'another site was deleted for good, and the log holds the full name of the model' => [function (Person $person, Site $site): void {
            Site::factory()->createOne()->forceDelete();
            Activity::query()->where('subject_type', $site->getMorphClass())->update(['subject_type' => Site::class]);
            roleWithoutItsSite($person, 'author');
        }],
        'only the sign-in role' => [function (Person $person): void {
            GrantPanelAccessAction::run($person);
        }],
    ]);

    it('leaves roles alone where every site keeps its own', function (): void {
        $person = somebody();
        roleWithoutItsSite($person, 'author');
        config(['permission.teams' => true]);
        resolve(PermissionRegistrar::class)->teams = true;

        try {
            expect(resolve(GiveSiteToRolesStoredWithoutOneStep::class)->run(upgradeContext()))->toBeTrue()
                ->and(rolesOf($person))->toBe(['author@account']);
        } finally {
            config(['permission.teams' => false]);
            resolve(PermissionRegistrar::class)->teams = false;
        }
    });
});

describe('in Site health', function (): void {
    it('is quiet when everybody can do their work', function (): void {
        $person = somebody();
        $person->assignRoleForSite($this->site, 'author');
        GrantPanelAccessAction::run($person);

        $result = resolve(PeopleCanWorkCheck::class)->check();

        expect($result->passed)->toBeTrue()->and($result->evidence['warning_count'])->toBe(0);
    });

    it('says how many people have a role but no site, or cannot sign in, and what to do', function (): void {
        roleWithoutItsSite(somebody('no-site@example.test'), 'author');
        somebody('no-sign-in@example.test')->assignRoleForSite($this->site, 'editor');

        $result = resolve(PeopleCanWorkCheck::class)->check();

        expect($result->evidence)->toMatchArray(['warning_count' => 2, 'no_site' => 1, 'no_sign_in' => 1])
            ->and($result->message)->toContain('no site')->toContain('sign in')
            ->and($result->remediation)->toContain('Give a role')
            // A report can be passed on, so it never names anybody.
            ->and(json_encode($result->evidence) . $result->message)->not->toContain('example.test')->not->toContain('Avery');
    });

    it('shows it on the page to somebody who looks after every site, and to nobody else', function (): void {
        roleWithoutItsSite(somebody('no-site@example.test'), 'author');
        $sections = static fn (): array => resolve(PeopleSiteHealthReportExtender::class)->sections();

        signInOwner();
        $check = $sections()[0]->checks[0];
        expect($check->needsAttention())->toBeTrue()->and($check->detail)->toContain('no site')->and($check->fixUrl)->toBe(UserResource::getUrl('index', ['filters' => ['cannot_work' => ['isActive' => true]]], panel: 'admin'));

        $administrator = somebody('one-site@example.test');
        $administrator->assignRoleForSite($this->site, 'administrator');

        test()->actingAs($administrator->refresh());
        expect($sections())->toBe([]);
    });

    it('opens the Users list at the people it counted', function (): void {
        $counted = [somebody('no-site@example.test'), somebody('no-sign-in@example.test')];
        roleWithoutItsSite($counted[0], 'author');
        $counted[1]->assignRoleForSite($this->site, 'editor');
        $working = somebody('working@example.test');
        $working->assignRoleForSite($this->site, 'author');
        GrantPanelAccessAction::run($working);
        signInOwner();

        parse_str((string) parse_url((string) resolve(PeopleSiteHealthReportExtender::class)->sections()[0]->checks[0]->fixUrl, PHP_URL_QUERY), $query);

        Livewire::withQueryParams($query)->test(ListUsers::class)
            ->assertCanSeeTableRecords($counted)
            ->assertCanNotSeeTableRecords([$working, auth()->user()])
            ->assertCountTableRecords(PeopleWhoCannotWork::count()->total());
    });

    it('says how many people look after every site, as information and not as a warning', function (): void {
        $check = resolve(PeopleCanWorkCheck::class);
        signInOwner();
        $one = $check->check();
        somebody('second-owner@example.test')->assignGlobalRole('super_admin');
        binnedPerson('binned-owner@example.test')->assignGlobalRole('super_admin');
        $two = $check->check();
        $row = resolve(PeopleSiteHealthReportExtender::class)->sections()[0]->checks[0];

        expect($one->message)->toContain('1 person looks after every site.')
            ->and($two->message)->toContain('2 people look after every site.')->toContain('Everybody with a role can sign in')
            ->and($two->isWarning())->toBeFalse()
            ->and($two->remediation)->toBeNull()
            ->and($two->evidence)->toMatchArray(['every_site' => 2, 'warning_count' => 0])
            ->and($row->passes())->toBeTrue()
            ->and($row->detail)->toContain('2 people look after every site.');
    });

    it('says nothing of it where the application keeps its own accounts', function (): void {
        signInOwner();
        config(['capell.install.mode' => 'embedded']);

        expect(resolve(PeopleCanWorkCheck::class)->check()->message)->not->toContain('every site');
    });

    it('does not count an account in the bin or one that is gone', function (): void {
        roleWithoutItsSite(binnedPerson('binned@example.test'), 'author');
        binnedPerson('binned-too@example.test')->assignRoleForSite($this->site, 'author');
        DB::table('model_has_roles')->insert(['role_id' => roleId('author'), 'model_type' => (new Person)->getMorphClass(), 'model_id' => 987654, 'team_id' => null]);

        expect(resolve(PeopleCanWorkCheck::class)->check()->evidence)->toMatchArray(['warning_count' => 0, 'no_site' => 0, 'no_sign_in' => 0]);
    });

    it('counts a role stored under the full name of the model as well', function (): void {
        $row = static fn (Person $person, ?int $site): array => ['role_id' => roleId('author'), 'model_type' => Person::class, 'model_id' => $person->getKey(), 'team_id' => $site];
        DB::table('model_has_roles')->insert([
            $row(somebody('no-site@example.test'), null),
            $row(somebody('no-sign-in@example.test'), (int) $this->site->getKey()),
        ]);

        expect(resolve(PeopleCanWorkCheck::class)->check()->evidence)->toMatchArray(['no_site' => 1, 'no_sign_in' => 1]);
    });

    it('says when it stopped asking who can sign in', function (int $people, bool $stopped): void {
        $rows = array_map(static fn (int $number): array => ['name' => 'Avery', 'email' => sprintf('person-%d@example.test', $number), 'password' => 'x'], range(1, $people));
        DB::table('users')->insert($rows);
        DB::table('model_has_roles')->insert(DB::table('users')->pluck('id')->map(fn (mixed $id): array => [
            'role_id' => roleId('author'), 'model_type' => (new Person)->getMorphClass(), 'model_id' => $id, 'team_id' => $this->site->getKey(),
        ])->all());

        $result = resolve(PeopleCanWorkCheck::class)->check();

        expect($result->evidence['no_sign_in'])->toBe(250)
            ->and($result->evidence['stopped_early'])->toBe($stopped)
            ->and(str_contains($result->message, 'It stopped after 250 people, so there can be more.'))->toBe($stopped);
    })->with(['exactly as many as it asks' => [250, false], 'one more' => [251, true]]);

    it('does not count people whose role opens nothing in the admin', function (): void {
        Role::query()->create(['name' => 'members', 'guard_name' => 'web']);
        roleWithoutItsSite(somebody(), 'members');

        expect(resolve(PeopleCanWorkCheck::class)->check()->evidence['warning_count'])->toBe(0);
    });
});
