<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\AcceptUserInvitationAction;
use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Diagnostics\Checks\PeopleCanWorkCheck;
use Capell\Admin\Support\Diagnostics\PeopleSiteHealthReportExtender;
use Capell\Admin\Support\Upgrade\GiveSiteToRolesStoredWithoutOneStep;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Publishing\PublishSentinel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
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

/** @return list<string> "role@site", or "role@account" for one that names no site */
function rolesOf(Person $person): array
{
    return array_values(DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->where('model_id', $person->getKey())->orderBy('roles.name')->orderBy('model_has_roles.team_id')
        ->get(['roles.name', 'model_has_roles.team_id'])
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

        expect($step->shouldRun($context))->toBeTrue()->and($step->run($context))->toBeTrue();

        expect(rolesOf($person))->toEqualCanonicalizing(['author@' . $this->site->getKey(), 'panel_user@account'])
            ->and($step->shouldRun($context))->toBeFalse()
            ->and(implode(' ', $context->takeNotes()))->toContain('1 person');
        changesTheDraft($person, $this->draft);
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
            expect(resolve(GiveSiteToRolesStoredWithoutOneStep::class)->shouldRun(upgradeContext()))->toBeFalse();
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
        expect($check->needsAttention())->toBeTrue()->and($check->detail)->toContain('no site')->and($check->fixUrl)->toBe(UserResource::getUrl(panel: 'admin'));

        $administrator = somebody('one-site@example.test');
        $administrator->assignRoleForSite($this->site, 'administrator');

        test()->actingAs($administrator->refresh());
        expect($sections())->toBe([]);
    });

    it('does not count people whose role opens nothing in the admin', function (): void {
        Role::query()->create(['name' => 'members', 'guard_name' => 'web']);
        roleWithoutItsSite(somebody(), 'members');

        expect(resolve(PeopleCanWorkCheck::class)->check()->evidence['warning_count'])->toBe(0);
    });
});
