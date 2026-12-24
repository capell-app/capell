<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Media;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\EmbeddedAbilityGate;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Permissions\TraitUserAccess;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pest\Expectation;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['capell.install.mode' => 'embedded']);

    app()->instance(RoleTemplatePermissions::class, new class implements RoleTemplatePermissions
    {
        public function permissionsFor(RoleTemplate $template): array
        {
            return match ($template) {
                RoleTemplate::Author => ['Update:Page'],
                RoleTemplate::Editor => ['Update:Page', 'Publish:Page'],
                RoleTemplate::Administrator => ['Update:Page', 'Publish:Page', 'Update:Site'],
            };
        }

        public function developerToolPermissions(): array
        {
            return ['Update:Blueprint'];
        }

        public function declaredPermissions(): array
        {
            return ['Update:Page', 'Publish:Page', 'Update:Site', 'Update:Blueprint', 'impersonate_users'];
        }
    });
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    config(['capell.install.mode' => 'standalone']);
});

function embeddedAccess(): UserAccess
{
    return resolve(UserAccess::class);
}

function hostUser(): User
{
    return User::query()->create(['name' => 'Host user', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')]);
}

function onSite(?Site $site, Closure $check): mixed
{
    return PermissionTeamContext::run($site?->getKey(), $check);
}

it('answers from the embedded store only when the install mode is embedded', function (): void {
    expect(resolve(UserAccess::class))->toBeInstanceOf(EmbeddedUserAccess::class);

    config(['capell.install.mode' => 'standalone']);

    expect(resolve(UserAccess::class))->toBeInstanceOf(TraitUserAccess::class);
});

it('gives a user with no assignment no Capell role, permission or site', function (): void {
    $site = Site::factory()->create();
    $user = hostUser();

    onSite($site, function () use ($user): void {
        expect(embeddedAccess()->hasPermission($user, 'Update:Page'))->toBeFalse()
            ->and(embeddedAccess()->roleNames($user))->toBe([])
            ->and(embeddedAccess()->permissionNames($user))->toBe([])
            ->and(embeddedAccess()->assignedSiteIds($user)->all())->toBe([])
            ->and(embeddedAccess()->isGlobalAdministrator($user))->toBeFalse();
    });
});

it('ignores roles and permissions the host gave the user in its own Spatie tables', function (): void {
    $site = Site::factory()->create();
    $user = hostUser();
    $hostRole = Role::findOrCreate('host-manager', 'web');
    $hostRole->givePermissionTo(Permission::findOrCreate('Update:Page', 'web'));

    $user->assignRole($hostRole);
    $user->assignRole(Role::findOrCreate('super_admin', 'web'));

    expect(resolve(EmbeddedUserAccess::class)->rolesOnSite($user, $site))->toHaveCount(0);

    onSite($site, function () use ($user): void {
        expect(embeddedAccess()->hasPermission($user, 'Update:Page'))->toBeFalse()
            ->and(embeddedAccess()->holdsAnyRole($user, ['host-manager', 'super_admin']))->toBeFalse()
            ->and(embeddedAccess()->isGlobalAdministrator($user))->toBeFalse()
            ->and(SiteAccess::forActor($user)->canSiteId((int) PermissionTeamContext::activeTeamId()))->toBeFalse();
    });
});

it('grants a template only on the site it was given on', function (): void {
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    $user = hostUser();
    embeddedAccess()->assignOnSite($user, $siteA, RoleTemplate::Author->value);

    onSite($siteA, function () use ($user, $siteA): void {
        expect(embeddedAccess()->hasPermission($user, 'Update:Page'))->toBeTrue()
            ->and(embeddedAccess()->hasPermission($user, 'Publish:Page'))->toBeFalse()
            ->and(embeddedAccess()->holdsAnyRole($user, 'author'))->toBeTrue()
            ->and(embeddedAccess()->assignedSiteIds($user)->all())->toBe([(int) $siteA->getKey()])
            ->and(SiteAccess::forActor($user)->can($siteA))->toBeTrue();
    });

    onSite($siteB, function () use ($user, $siteB): void {
        expect(embeddedAccess()->hasPermission($user, 'Update:Page'))->toBeFalse()
            ->and(embeddedAccess()->roleNames($user))->toBe([])
            ->and(SiteAccess::forActor($user)->can($siteB))->toBeFalse();
    });

    onSite(null, fn (): Expectation => expect(embeddedAccess()->hasPermission($user, 'Update:Page'))->toBeFalse());

    expect(embeddedAccess()->assignedSiteIds($user, acrossAllSites: true)->all())->toBe([(int) $siteA->getKey()]);
});

it('grants a template given without a site on every site', function (): void {
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    $user = hostUser();
    embeddedAccess()->assignGlobally($user, RoleTemplate::Administrator->value);

    foreach ([$siteA, $siteB] as $site) {
        onSite($site, fn (): Expectation => expect(embeddedAccess()->hasPermission($user, 'Update:Site'))->toBeTrue()
            ->and(embeddedAccess()->hasPermission($user, 'Update:Blueprint'))->toBeFalse()
            ->and(SiteAccess::forActor($user)->can($site))->toBeTrue());
    }

    expect(embeddedAccess()->assignedSiteIds($user, acrossAllSites: true)->sort()->values()->all())
        ->toBe(Site::query()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
});

it('counts only an administrator on every site with developer tools on as the owner', function (RoleTemplate $template, bool $everySite, bool $developerTools, bool $isOwner): void {
    $site = Site::factory()->create();
    $user = hostUser();
    $everySite
        ? embeddedAccess()->assignGlobally($user, $template->value)
        : embeddedAccess()->assignOnSite($user, $site, $template->value);
    $user->forceFill([DeveloperTools::COLUMN => $developerTools])->save();

    expect(embeddedAccess()->isGlobalAdministrator($user))->toBe($isOwner)
        ->and(SiteAccess::forActor($user)->isGlobal())->toBe($isOwner);

    onSite($site, function () use ($user, $developerTools, $isOwner): void {
        expect(embeddedAccess()->hasPermission($user, 'Update:Blueprint'))->toBe($developerTools)
            // Named by no role and by no switch.
            ->and(embeddedAccess()->hasPermission($user, 'Create:Site'))->toBe($isOwner)
            // The accounts are the application's, the owner's own power included.
            ->and(resolve(Gate::class)->forUser($user)->allows('impersonate_users'))->toBeFalse();
    });
})->with([
    'an administrator everywhere with the tools' => [RoleTemplate::Administrator, true, true, true],
    'an administrator everywhere without them' => [RoleTemplate::Administrator, true, false, false],
    'an administrator on one site with them' => [RoleTemplate::Administrator, false, true, false],
    'an editor everywhere with them' => [RoleTemplate::Editor, true, true, false],
]);

it("shows the owner the files and activity of Capell records, and none of the application's own", function (): void {
    $site = Site::factory()->create();
    $owner = hostUser();
    embeddedAccess()->assignGlobally($owner, RoleTemplate::Administrator->value);
    $owner->forceFill([DeveloperTools::COLUMN => true])->save();
    $file = fn (string $type, int $id): Media => Media::query()->withoutGlobalScopes()->findOrFail(DB::table('media')->insertGetId([
        'uuid' => (string) Str::uuid(), 'model_type' => $type, 'model_id' => $id, 'collection_name' => 'default', 'name' => 'file', 'file_name' => 'file.png',
        'disk' => 'public', 'size' => 1, 'manipulations' => '[]', 'custom_properties' => '[]', 'generated_conversions' => '[]', 'responsive_images' => '[]',
    ]));
    $activity = fn (string $type, int $id): Activity => Activity::query()->create(['description' => 'updated', 'subject_type' => $type, 'subject_id' => $id]);
    [$ours, $theirs] = [$file($site->getMorphClass(), $site->id), $file('App\\Models\\Invoice', 7)];
    [$ourActivity, $theirActivity] = [$activity($site->getMorphClass(), $site->id), $activity('App\\Models\\Invoice', 7)];
    $access = SiteAccess::forActor($owner);

    expect($access->scopeMedia(Media::query()->withoutGlobalScopes())->pluck('id')->all())->toBe([$ours->id])
        ->and($access->canUseMedia($ours))->toBeTrue()
        ->and($access->canUseMedia($theirs))->toBeFalse()
        ->and($access->query(Activity::class)->whereKey([$ourActivity->id, $theirActivity->id])->pluck('id')->all())->toBe([$ourActivity->id])
        ->and($access->canUseRecord($theirActivity))->toBeFalse();
});

it("does not share one user's assignment with another user", function (): void {
    $site = Site::factory()->create();
    $editor = hostUser();
    $other = hostUser();
    embeddedAccess()->assignOnSite($editor, $site, RoleTemplate::Editor->value);

    onSite($site, fn (): Expectation => expect(embeddedAccess()->hasPermission($other, 'Update:Page'))->toBeFalse());
});

it('refuses a role that is not a Capell role template and stores nothing', function (string $role): void {
    $user = hostUser();

    expect(fn () => embeddedAccess()->assignGlobally($user, $role))->toThrow(InvalidArgumentException::class)
        ->and(RoleAssignment::query()->count())->toBe(0);
})->with(['super_admin', 'admin', 'developer', 'host-manager']);

it('takes a template away again', function (): void {
    $site = Site::factory()->create();
    $user = hostUser();
    $access = resolve(EmbeddedUserAccess::class);
    $access->assignOnSite($user, $site, RoleTemplate::Author->value);
    $access->assignOnSite($user, $site, RoleTemplate::Author->value);

    expect(RoleAssignment::query()->count())->toBe(1);

    $access->revoke($user, RoleTemplate::Author, $site);

    onSite($site, fn (): Expectation => expect(embeddedAccess()->hasPermission($user, 'Update:Page'))->toBeFalse());
});

it('answers Capell abilities through the Gate and leaves host abilities to the host', function (): void {
    $site = Site::factory()->create();
    $gate = new AccessGate(app(), fn (): null => null);
    app()->instance(Gate::class, $gate);
    $gate->define('host.reports', fn (): bool => true);
    // A host gate that would hand out a Capell ability to everyone.
    $gate->define('Publish:Page', fn (): bool => true);
    EmbeddedAbilityGate::register($gate);

    $editor = hostUser();
    $stranger = hostUser();
    embeddedAccess()->assignOnSite($editor, $site, RoleTemplate::Author->value);

    onSite($site, function () use ($gate, $editor, $stranger): void {
        expect($gate->forUser($editor)->allows('Update:Page'))->toBeTrue()
            ->and($gate->forUser($editor)->allows('Publish:Page'))->toBeFalse()
            ->and($gate->forUser($stranger)->allows('Update:Page'))->toBeFalse()
            ->and($gate->forUser($stranger)->allows('impersonate_users'))->toBeFalse()
            ->and($gate->forUser($stranger)->allows('host.reports'))->toBeTrue()
            ->and($gate->forUser($editor)->allows('host.reports'))->toBeTrue();
    });
});

it('leaves every ability to the host when the install is standalone', function (): void {
    $gate = new AccessGate(app(), fn (): null => null);
    $gate->define('Publish:Page', fn (): bool => true);
    EmbeddedAbilityGate::register($gate);
    config(['capell.install.mode' => 'standalone']);

    expect($gate->forUser(hostUser())->allows('Publish:Page'))->toBeTrue();
});

it('gives the Administrator role on a single site, without the screens every site shares', function (): void {
    $site = Site::factory()->create();
    $other = Site::factory()->create();
    $user = hostUser();

    embeddedAccess()->assignOnSite($user, $site, RoleTemplate::Administrator->value);

    expect(RoleAssignment::query()->count())->toBe(1);

    onSite($site, fn (): Expectation => expect(embeddedAccess()->hasPermission($user, 'Update:Site'))->toBeTrue()
        ->and(embeddedAccess()->hasPermission($user, 'Update:Blueprint'))->toBeFalse());
    onSite($other, fn (): Expectation => expect(embeddedAccess()->hasPermission($user, 'Update:Site'))->toBeFalse());
});

it('reads a mistyped install mode as an error, never as standalone', function (mixed $value, ?InstallMode $expected): void {
    config(['capell.install.mode' => $value]);

    if (! $expected instanceof InstallMode) {
        expect(InstallMode::current(...))->toThrow(InvalidArgumentException::class);

        return;
    }

    expect(InstallMode::current())->toBe($expected);
})->with([
    'padded and capitalised' => [' Embedded ', InstallMode::Embedded],
    'unset' => [null, InstallMode::Standalone],
    'misspelt' => ['embeded', null],
    'not a string' => [true, null],
]);

it('treats a team id that is not a whole number as no Capell site', function (): void {
    $site = Site::factory()->create(['id' => 5]);
    $user = hostUser();
    embeddedAccess()->assignOnSite($user, $site, RoleTemplate::Editor->value);

    PermissionTeamContext::run('5f3c-team', fn (): Expectation => expect(embeddedAccess()->hasPermission($user, 'Update:Page'))->toBeFalse()
        ->and(embeddedAccess()->assignedSiteIds($user)->all())->toBe([]));
    PermissionTeamContext::run('5', fn (): Expectation => expect(embeddedAccess()->hasPermission($user, 'Update:Page'))->toBeTrue());
});

it('skips an unknown role value left in the table instead of failing', function (): void {
    $site = Site::factory()->create();
    $user = hostUser();
    embeddedAccess()->assignOnSite($user, $site, RoleTemplate::Editor->value);
    DB::table('capell_role_assignments')->insert(['assignable_type' => $user->getMorphClass(), 'assignable_id' => (string) $user->getKey(), 'template' => 'retired', 'site_id' => null]);

    onSite($site, fn (): Expectation => expect(embeddedAccess()->roleNames($user))->toBe(['editor']));
});

it('counts a role given on every site for every site until one is chosen', function (): void {
    [$siteA, $siteB] = Site::factory()->count(2)->create()->all();
    $everywhere = hostUser();
    embeddedAccess()->assignGlobally($everywhere, 'editor');
    $onOneSite = hostUser();
    embeddedAccess()->assignOnSite($onOneSite, $siteA, 'editor');

    expect(onSite(null, fn (): array => embeddedAccess()->assignedSiteIds($everywhere)->sort()->values()->all()))
        ->toBe([(int) $siteA->getKey(), (int) $siteB->getKey()])
        ->and(onSite($siteB, fn (): array => embeddedAccess()->assignedSiteIds($everywhere)->all()))->toBe([(int) $siteB->getKey()])
        // What a role on one site allows must not count anywhere until that site is chosen.
        ->and(onSite(null, fn (): array => embeddedAccess()->assignedSiteIds($onOneSite)->all()))->toBe([]);
});
