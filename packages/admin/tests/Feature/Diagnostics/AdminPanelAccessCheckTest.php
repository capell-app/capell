<?php

declare(strict_types=1);

use Capell\Admin\Actions\Diagnostics\CheckAdminPanelAccessAction;
use Capell\Admin\Tests\Fixtures\Models\DiagnosticsDeniedUser;
use Capell\Admin\Tests\Fixtures\Models\DiagnosticsHostUser;
use Capell\Core\Actions\Diagnostics\BuildDoctorReportAction;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

it('uses the capell role when the Shield super-admin role is not configured', function (): void {
    $shieldSuperAdmin = config('filament-shield.super_admin');
    assert(is_array($shieldSuperAdmin));
    unset($shieldSuperAdmin['name']);

    config()->set('capell.roles.super_admin', 'capell-configured-admin');
    config()->set('filament-shield.super_admin', $shieldSuperAdmin);

    $result = CheckAdminPanelAccessAction::run();

    expect($result->evidence['role_name'])->toBe('capell-configured-admin');
});

it('prefers the Shield super-admin role over the capell fallback', function (): void {
    config()->set('capell.roles.super_admin', 'capell-configured-admin');
    config()->set('filament-shield.super_admin.name', 'shield-super-admin');

    $result = CheckAdminPanelAccessAction::run();

    expect($result->evidence['role_name'])->toBe('shield-super-admin');
});

it('reports critical evidence when no configured users exist', function (): void {
    $result = CheckAdminPanelAccessAction::run();

    expect($result->passed)->toBeFalse()
        ->and($result->id)->toBe('core.admin.access')
        ->and($result->evidence['user_count'])->toBe(0)
        ->and($result->evidence)->not->toHaveKeys(['email', 'name']);
});

it('proves effective access for a correctly assigned admin', function (): void {
    $user = User::factory()->createOne();
    $role = Role::query()->firstOrCreate([
        'name' => config('filament-shield.super_admin.name', 'super_admin'),
        'guard_name' => 'web',
    ]);
    $user->assignRole($role);

    $result = CheckAdminPanelAccessAction::run();

    expect($result->passed)->toBeTrue()
        ->and($result->evidence['accessible_user_count'])->toBe(1)
        ->and($result->evidence['matching_assignment_count'])->toBe(1);
});

it('rejects orphan, wrong-guard, and wrong-morph role assignments', function (string $guard, string $morphType, bool $orphan): void {
    $user = User::factory()->createOne();
    $role = Role::query()->firstOrCreate([
        'name' => config('filament-shield.super_admin.name', 'super_admin'),
        'guard_name' => $guard,
    ]);
    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $morphType,
        'model_id' => $orphan ? $user->getKey() + 1 : $user->getKey(),
        'team_id' => null,
    ]);

    $result = CheckAdminPanelAccessAction::run();

    expect($result->passed)->toBeFalse()
        ->and($result->evidence['accessible_user_count'])->toBe(0);
})->with([
    'orphan assignment' => ['web', User::class, true],
    'wrong guard' => ['api', User::class, false],
    'wrong morph type' => ['web', 'another-user-type', false],
]);

it('rejects an invalid configured user model', function (): void {
    config()->set('auth.providers.users.model', stdClass::class);

    $result = CheckAdminPanelAccessAction::run();

    expect($result->passed)->toBeFalse()
        ->and($result->message)->toContain('user model is invalid');
});

it('rejects users whose real panel access contract denies access', function (): void {
    config()->set('auth.providers.users.model', DiagnosticsDeniedUser::class);
    DiagnosticsDeniedUser::query()->create([
        'name' => 'Denied',
        'email' => 'denied@example.test',
        'password' => bcrypt('password'),
    ]);

    $result = CheckAdminPanelAccessAction::run();

    expect($result->passed)->toBeFalse()
        ->and($result->evidence['accessible_user_count'])->toBe(0);
});

it('reports when the users table is absent', function (): void {
    Schema::shouldReceive('hasTable')
        ->andReturnUsing(static fn (string $table): bool => $table !== 'users')
        ->byDefault();

    $result = CheckAdminPanelAccessAction::run();

    expect($result->passed)->toBeFalse()
        ->and($result->message)->toBe('The users table does not exist.');
});

it('reports users without an effective admin role assignment', function (): void {
    User::factory()->createOne();

    $result = CheckAdminPanelAccessAction::run();

    expect($result->passed)->toBeFalse()
        ->and($result->message)->toBe('Users exist but no role assignments were found.');
});

it('contributes the Admin-owned access check to the Core doctor report', function (): void {
    $checks = BuildDoctorReportAction::run(includePackageDoctors: false)->checks;

    expect($checks->where('id', 'core.admin.access'))->toHaveCount(1);
});

it('reports an unregistered panel instead of treating the missing panel as registered', function (): void {
    $user = User::factory()->createOne();
    $user->assignRole(Role::query()->firstOrCreate([
        'name' => config('filament-shield.super_admin.name', 'super_admin'),
        'guard_name' => 'web',
    ]));
    config()->set('capell-admin.panel.id', 'missing-panel');

    $result = CheckAdminPanelAccessAction::run();

    expect($result->evidence['panel_id'])->toBe('missing-panel')
        ->and($result->evidence['panel_registered'])->toBeFalse();
});

describe('inside a host panel', function (): void {
    beforeEach(function (): void {
        config()->set('capell.install.mode', 'embedded');
        config()->set('auth.providers.users.model', DiagnosticsHostUser::class);
        // The morph name the application's own User model has.
        Relation::morphMap(['User' => DiagnosticsHostUser::class]);
        $this->person = DiagnosticsHostUser::query()->create(['name' => 'Owner', 'email' => 'owner@acme.test', 'password' => bcrypt('password')]);
    });

    afterEach(fn (): array => Relation::morphMap(['User' => User::class]));

    it('accepts an ordinary Laravel account that holds a Capell role on a local machine', function (): void {
        config()->set('app.env', 'local');
        resolve(EmbeddedUserAccess::class)->assignGlobally($this->person, 'administrator');

        $result = CheckAdminPanelAccessAction::run();

        expect($result->passed)->toBeTrue()
            ->and($result->evidence['accessible_user_count'])->toBe(1)
            ->and($result->evidence['matching_assignment_count'])->toBe(1);
    });

    it('says how to let people in when the same account is on a server', function (): void {
        config()->set('app.env', 'production');
        resolve(EmbeddedUserAccess::class)->assignGlobally($this->person, 'administrator');

        $result = CheckAdminPanelAccessAction::run();

        expect($result->passed)->toBeFalse()
            ->and($result->message)->toBe('Nobody with a Capell role can open the panel.')
            ->and($result->remediation)->toContain('FilamentUser');
    });

    it('says that nobody holds a Capell role', function (): void {
        config()->set('app.env', 'local');

        $result = CheckAdminPanelAccessAction::run();

        expect($result->passed)->toBeFalse()
            ->and($result->message)->toBe('Nobody has been given a Capell role.');
    });
});
