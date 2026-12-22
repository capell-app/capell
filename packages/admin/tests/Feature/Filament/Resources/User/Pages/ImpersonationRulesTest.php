<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Actions\Users\ImpersonateAction;
use Capell\Admin\Filament\Resources\Users\Actions\UserAccountActions;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Models\Concerns\HasImpersonation;
use Capell\Admin\Policies\RolePolicy;
use Capell\Admin\Policies\UserPolicy;
use Capell\Admin\Support\Impersonation\GuardedImpersonateManager;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Support\PrintedUserModel;
use Filament\Actions\Action;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Facades\Impersonation;
use STS\FilamentImpersonate\ImpersonateManager;

uses()->group('user');

/*
 * Who may act as someone else is decided twice: by Capell, and by the application when its User model has a rule.
 * Everything here goes through the button on the Users screen or the action behind it, as the person who is
 * signed in. Nothing calls the rules by hand.
 */
beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    test()->site = Site::factory()->createOne();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(test()->site->getKey());
    test()->directory = sys_get_temp_dir() . '/capell-impersonation-' . bin2hex(random_bytes(6));
    File::makeDirectory(test()->directory);
});

afterEach(function (): void {
    Impersonation::clear();
    auth()->forgetGuards();
    session()->flush();
    File::deleteDirectory(test()->directory);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

const HOUSE_RULES = <<<'PHP'
    public function canImpersonate(): bool { return $this->email !== 'trainee@example.test'; }

    public function canBeImpersonated(?\Illuminate\Contracts\Auth\Authenticatable $actor = null): bool
    {
        return $this->email !== 'director@example.test' && $actor?->email !== 'newcomer@example.test';
    }
PHP;

const ROLE_TRAITS = "    use \\Spatie\\Permission\\Traits\\HasRoles;\n    use \\Capell\\Core\\Models\\Concerns\\HasSitePermissions;\n";

/** A User model with code of its own, which the install therefore does not edit. */
function applicationUser(string $body = '', string $before = '', string $extends = 'Authenticatable'): string
{
    return <<<PHP
<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

{$before}

class User extends {$extends}
{
    use Notifiable;

{$body}

    public function initials(): string
    {
        return 'AB';
    }
}
PHP;
}

/** @param class-string<User> $model */
function useAsCapellAccounts(string $model): void
{
    Relation::morphMap([$model => $model]);
    Gate::policy($model, UserPolicy::class);
    // The fixture policy for roles takes only the fixture's User model.
    Gate::policy(Role::class, RolePolicy::class);
}

/**
 * @param  class-string<User>  $model
 * @param  list<string>  $permissions
 */
function personOf(string $model, string $email, array $permissions = []): User
{
    return PermissionTeamContext::run(test()->site->getKey(), static function () use ($model, $email, $permissions): User {
        $user = new $model;
        $user->forceFill(['name' => 'Someone', 'email' => $email, 'password' => bcrypt('password')])->save();
        $user->assignRoleForSite(test()->site, Role::findOrCreate('test-site-member', 'web'));

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->refresh();
    });
}

/** @param class-string<User> $model */
function supportPerson(string $model, string $email = 'helper@example.test'): User
{
    return personOf($model, $email, [CapellPermission::ImpersonateUsers->name(), 'ViewAny:User', 'Update:User']);
}

function expectRefused(User $actor, User $target, string $why): void
{
    test()->actingAs($actor, 'web');

    Livewire::test(ListUsers::class)->assertTableActionHidden('impersonate', $target);

    // The action decides for itself, whether or not the button is shown.
    expect(Impersonate::make()->impersonate($target))->toBeFalse($why)
        ->and(Impersonation::isImpersonating())->toBeFalse($why)
        ->and(auth()->id())->toBe($actor->getKey(), $why);
}

function expectAllowed(User $actor, User $target): void
{
    test()->actingAs($actor, 'web');

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('impersonate', $target)
        ->callTableAction('impersonate', $target);

    expect(Impersonation::isImpersonating())->toBeTrue()
        ->and(session('impersonated_by'))->toBe($actor->getKey())
        ->and(auth()->id())->toBe($target->getKey());
}

it('asks both the application and Capell, wherever the application wrote its rule', function (string $source): void {
    $model = PrintedUserModel::paste(test()->directory, $source)->class;
    useAsCapellAccounts($model);
    $helper = supportPerson($model);
    $staff = personOf($model, 'staff@example.test');

    expectRefused(supportPerson($model, 'trainee@example.test'), $staff, 'the application says who may act as others');
    expectRefused($helper, personOf($model, 'director@example.test'), 'the application says who nobody may act as');
    expectRefused(supportPerson($model, 'newcomer@example.test'), $staff, 'the application judges who is asking');
    expectRefused(personOf($model, 'visitor@example.test', ['ViewAny:User']), $staff, 'Capell asks for its permission');
    expectRefused($helper, supportPerson($model, 'colleague@example.test'), 'Capell protects people who hold its permission');
    expectAllowed($helper, $staff);
    expect(class_uses_recursive($model))->not->toHaveKey(HasImpersonation::class);
})->with([
    'in the class' => [applicationUser(HOUSE_RULES)],
    'in a trait' => [applicationUser('    use HouseRules;', "trait HouseRules\n{\n" . HOUSE_RULES . "\n}")],
    'in a trait of a trait' => [applicationUser('    use OfficeRules;', "trait HouseRules\n{\n" . HOUSE_RULES . "\n}\n\ntrait OfficeRules\n{\n    use HouseRules;\n}")],
    'in a trait, with a second name' => [applicationUser('    use HouseRules { canImpersonate as mayHelp; canBeImpersonated as protected mayBeHelped; }', "trait HouseRules\n{\n" . HOUSE_RULES . "\n}")],
    'in a parent class' => [applicationUser('', "abstract class Member extends Authenticatable\n{\n" . HOUSE_RULES . "\n}", 'Member')],
    'in a trait of a parent class' => [applicationUser('', "trait HouseRules\n{\n" . HOUSE_RULES . "\n}\n\nabstract class Member extends Authenticatable\n{\n    use HouseRules;\n}", 'Member')],
    'in a parent class that forbids changing it' => [applicationUser('', "abstract class Member extends Authenticatable\n{\n" . str_replace('public function', 'final public function', HOUSE_RULES) . "\n}", 'Member')],
    'in a parent class, for its own use' => [applicationUser('', "abstract class Member extends Authenticatable\n{\n" . str_replace('public function', 'private function', HOUSE_RULES) . "\n}", 'Member')],
    'in a parent class, answering with a number' => [applicationUser('', "abstract class Member extends Authenticatable\n{\n" . str_replace([': bool', 'return '], [': int', 'return (int) ('], str_replace(';', ');', HOUSE_RULES)) . "\n}", 'Member')],
    'for a person it cannot do without' => [applicationUser(str_replace('?\Illuminate\Contracts\Auth\Authenticatable $actor = null', 'User $actor', HOUSE_RULES))],
]);

it('keeps the meaning of a rule that asks the other one', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser('', <<<'PHP'
trait HouseRules
{
    public function canImpersonate(): bool { return str_ends_with($this->email, '@helpdesk.test'); }

    public function canBeImpersonated(): bool { return ! $this->canImpersonate(); }
}

abstract class Member extends Authenticatable
{
    use HouseRules;
}
PHP, 'Member'))->class;
    useAsCapellAccounts($model);
    $helper = supportPerson($model, 'helper@helpdesk.test');

    // They hold nothing of Capell's, so only the application knows they are on the help desk.
    expectRefused($helper, personOf($model, 'colleague@helpdesk.test'), 'nobody acts as the help desk');
    expectAllowed($helper, personOf($model, 'staff@example.test'));
});

it('refuses when a rule of the application cannot be answered', function (string $rule): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser($rule))->class;
    useAsCapellAccounts($model);

    expectRefused(supportPerson($model), personOf($model, 'staff@example.test'), 'nobody knows the answer');
})->with([
    'it needs something other than a person' => ['    public function canBeImpersonated(string $reason): bool { return $reason !== ""; }'],
    'it judges another kind of person' => ['    public function canBeImpersonated(?\Capell\Tests\Fixtures\Models\User $actor = null): bool { return $actor === null; }'],
    'it answers with a list' => ['    public function canBeImpersonated() { return ["no"]; }'],
    'it answers with an object' => ['    public function canBeImpersonated() { return new \stdClass; }'],
    'it answers with a refusal' => ['    public function canBeImpersonated(): \\' . Response::class . ' { return \\' . Response::class . '::deny(); }'],
]);

it('asks Capell when the application has no rule, with its trait and without', function (bool $trait): void {
    $model = $trait
        ? PrintedUserModel::paste(test()->directory, applicationUser())->class
        : PrintedUserModel::declare(test()->directory, applicationUser(ROLE_TRAITS));
    expect(array_key_exists(HasImpersonation::class, class_uses_recursive($model)))->toBe($trait);

    useAsCapellAccounts($model);
    $helper = supportPerson($model);
    $staff = personOf($model, 'staff@example.test');

    expectRefused(personOf($model, 'visitor@example.test', ['ViewAny:User']), $staff, 'Capell asks for its permission');
    expectRefused($helper, supportPerson($model, 'colleague@example.test'), 'Capell protects people who hold its permission');
    expectRefused($helper, personOf($model, 'stronger@example.test', ['Delete:Page']), 'Capell protects people who may do more');
    expectAllowed($helper, $staff);
})->with(['with the trait' => [true], 'without the trait' => [false]]);

it('leaves a model that changes a method of the trait as it was', function (): void {
    $model = PrintedUserModel::declare(test()->directory, applicationUser(ROLE_TRAITS . <<<'PHP'
    use \Capell\Admin\Models\Concerns\HasImpersonation { canBeImpersonated as capellAllows; }

    public function canBeImpersonated(?Authenticatable $actor = null): bool
    {
        return $this->email === 'trainer@example.test' || ($this->capellAllows($actor) && $this->email !== 'director@example.test');
    }
PHP));
    useAsCapellAccounts($model);
    $helper = supportPerson($model);

    expectRefused($helper, personOf($model, 'director@example.test'), 'the model refuses it');
    expectRefused($helper, supportPerson($model, 'colleague@example.test'), 'the model asks Capell');
    expectAllowed($helper, supportPerson($model, 'trainer@example.test'));
});

it('asks Capell when the application starts it with an action or code of its own', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser(HOUSE_RULES))->class;
    useAsCapellAccounts($model);
    $visitor = personOf($model, 'visitor@example.test');
    $staff = personOf($model, 'staff@example.test');
    test()->actingAs($visitor, 'web');

    $action = new class('own') extends Impersonate {};

    expect($action->impersonate($staff))->toBeFalse()
        ->and(Impersonation::enter($visitor, $staff, 'web'))->toBeFalse()
        ->and(Impersonation::isImpersonating())->toBeFalse()
        ->and(auth()->id())->toBe($visitor->getKey());

    test()->actingAs($helper = supportPerson($model), 'web');

    expect($action->impersonate($staff))->toBeTruthy()
        ->and(session('impersonated_by'))->toBe($helper->getKey());
});

/**
 * An application with a second model for signing in, on a table of its own or on the users table, and a guard for it.
 *
 * @return array{class-string<User>, class-string<User>}
 */
function applicationWithCustomers(string $table, string $extends = 'Authenticatable'): array
{
    $model = PrintedUserModel::paste(test()->directory, applicationUser(HOUSE_RULES . <<<PHP

}

class Customer extends {$extends}
{
    protected \$table = '{$table}';

    public function canBeImpersonated(?\Illuminate\Contracts\Auth\Authenticatable \$actor = null): bool { return \$this->email !== 'private@example.test'; }
PHP))->class;
    $customer = str_replace('\\User', '\\Customer', $model);
    throw_unless(is_a($customer, User::class, true), RuntimeException::class, 'Expected a customer model.');
    useAsCapellAccounts($model);
    Relation::morphMap([$customer => $customer]);
    config()->set('auth.guards.customer', ['driver' => 'session', 'provider' => 'customers']);
    config()->set('auth.providers.customers', ['driver' => 'eloquent', 'model' => $customer]);

    if ($table === 'customers') {
        Schema::create('customers', function (Blueprint $table): void {
            $table->temporary();
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    return [$model, $customer];
}

/**
 * The customer with the same id as the person: the same row on the users table, another one on a table of its own.
 *
 * @param  class-string<User>  $customer
 */
function customerNumbered(string $customer, User $person): User
{
    if (new $customer()->getTable() === 'customers') {
        new $customer()->forceFill(['id' => $person->getKey(), 'name' => 'Customer', 'email' => $person->email, 'password' => 'secret'])->save();
    }

    return $customer::query()->whereKey($person->getKey())->sole();
}

const CUSTOMER_TABLES = ['a table of their own' => ['customers'], 'the users table' => ['users']];

it('leaves a button that signs in to a guard for customers to the application', function (string $table, bool $embedded): void {
    [$model, $customer] = applicationWithCustomers($table);
    $visitor = personOf($model, 'visitor@example.test');
    $private = customerNumbered($customer, personOf($model, 'private@example.test'));
    $shopper = customerNumbered($customer, personOf($model, 'shopper@example.test'));
    config()->set('capell.install.mode', $embedded ? 'embedded' : 'standalone');
    test()->actingAs($visitor, 'web');

    expect(Impersonate::make()->guard('customer')->impersonate($private))->toBeFalse()
        ->and(Impersonation::isImpersonating())->toBeFalse()
        ->and(Impersonate::make()->guard('customer')->impersonate($shopper))->toBeTruthy()
        ->and(session('impersonated_by'))->toBe($visitor->getKey())
        ->and(auth('customer')->user())->toBeInstanceOf($customer)
        ->and(auth('customer')->id())->toBe($shopper->getKey());
})->with(CUSTOMER_TABLES)->with(['standalone' => [false], 'embedded' => [true]]);

it('asks about the person who is signed in when the guard is the one for users', function (string $table, string $extends, ?string $guard): void {
    [$model, $customer] = applicationWithCustomers($table, $extends);
    $visitor = personOf($model, 'visitor@example.test');
    $helper = supportPerson($model);
    $staff = customerNumbered($customer, personOf($model, 'staff@example.test'));
    $director = customerNumbered($customer, personOf($model, 'director@example.test'));
    $colleague = customerNumbered($customer, supportPerson($model, 'colleague@example.test'));
    if ($table === 'customers') {
        // Nothing about the customer says that the user with their number is the director.
        $director->forceFill(['email' => 'shopper@example.test'])->save();
    }

    $button = static function () use ($guard): Impersonate {
        $button = Impersonate::make();

        return $guard === null ? $button : $button->guard($guard);
    };
    $own = static function () use ($guard): Impersonate {
        $own = new class('own') extends Impersonate {};

        return $guard === null ? $own : $own->guard($guard);
    };
    $refused = static function (User $actor, User $target) use ($button, $own, $guard): void {
        test()->actingAs($actor, 'web');

        expect($button()->record($target)->isVisible())->toBeFalse()
            ->and($button()->impersonate($target))->toBeFalse()
            ->and($own()->impersonate($target))->toBeFalse()
            ->and(Impersonation::enter($actor, $target, $guard))->toBeFalse()
            ->and(Impersonation::isImpersonating())->toBeFalse()
            ->and(auth('web')->id())->toBe($actor->getKey());
    };

    $refused($visitor, $staff);
    $refused($helper, $director);
    $refused($helper, $colleague);

    test()->actingAs($helper, 'web');
    expect($button()->impersonate($staff))->toBeTruthy()
        ->and(session('impersonated_by'))->toBe($helper->getKey())
        ->and(auth('web')->user())->toBeInstanceOf($model)
        ->and(auth('web')->id())->toBe($staff->getKey());
})->with([
    'a table of their own' => ['customers', 'Authenticatable'],
    'a table of their own, extending the users model' => ['customers', 'User'],
    'the users table' => ['users', 'Authenticatable'],
])->with(['no guard named' => [null], 'the guard for users named' => ['web']]);

it('refuses a customer whose number no user has when the guard is the one for users', function (): void {
    [$model, $customer] = applicationWithCustomers('customers');
    $shopper = new $customer;
    $shopper->forceFill(['id' => 987654, 'name' => 'Customer', 'email' => 'shopper@example.test', 'password' => 'secret'])->save();
    test()->actingAs($helper = supportPerson($model), 'web');

    expect(Impersonate::make()->impersonate($shopper))->toBeFalse()
        ->and(auth('web')->id())->toBe($helper->getKey());
});

it('asks Capell for a user whichever guard is named', function (): void {
    [$model] = applicationWithCustomers('users');
    test()->actingAs(personOf($model, 'visitor@example.test'), 'web');

    expect(Impersonate::make()->guard('customer')->impersonate(personOf($model, 'staff@example.test')))->toBeFalse();
});

it('leaves a button for customers without a guard to the application in an embedded install', function (string $table): void {
    [$model, $customer] = applicationWithCustomers($table);
    $visitor = personOf($model, 'visitor@example.test');
    $staff = customerNumbered($customer, personOf($model, 'staff@example.test'));
    config()->set('capell.install.mode', 'embedded');
    test()->actingAs($visitor, 'web');

    // Capell's own action asks in every install mode.
    expect(ImpersonateAction::make()->impersonate($staff))->toBeFalse()
        ->and(Impersonate::make()->impersonate($staff))->toBeTruthy()
        ->and(session('impersonated_by'))->toBe($visitor->getKey());
})->with(CUSTOMER_TABLES);

function makeSuperAdmin(User $user): User
{
    $role = PermissionTeamContext::run(null, static fn (): RoleContract => Role::findOrCreate((string) config('capell.roles.super_admin', 'super_admin'), 'web'));
    resolve(UserAccess::class)->assignGlobally($user, $role);

    return $user->refresh();
}

/**
 * A super admin who may impersonate: no comparison of permissions or sites limits them.
 *
 * @param  class-string<User>  $model
 */
function superAdmin(string $model, string $email = 'boss@example.test'): User
{
    return makeSuperAdmin(supportPerson($model, $email));
}

it('never offers a super admin', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser())->class;
    useAsCapellAccounts($model);
    $target = makeSuperAdmin(personOf($model, 'owner@example.test'));

    $boss = superAdmin($model);

    expectRefused($boss, $target, 'a super admin is asking, and does not hold the permission that is refused');
    expectAllowed($boss, personOf($model, 'staff@example.test'));
});

it('never offers an extension author', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser(<<<'PHP'
    public function authorProfile(): object
    {
        return new class($this->email === 'author@example.test')
        {
            public function __construct(private bool $published) {}

            public function exists(): bool { return $this->published; }
        };
    }
PHP))->class;
    useAsCapellAccounts($model);
    $boss = superAdmin($model);

    expectRefused($boss, personOf($model, 'author@example.test'), 'they publish extensions');
    expectAllowed($boss, personOf($model, 'staff@example.test'));
});

/**
 * The model allows everyone, so only the action itself can refuse.
 *
 * @return class-string<User>
 */
function modelThatAllowsEveryone(string $body = ''): string
{
    $model = PrintedUserModel::declare(test()->directory, applicationUser(ROLE_TRAITS . <<<'PHP'
    use \Capell\Admin\Models\Concerns\HasImpersonation;

    public function canImpersonate(): bool { return true; }

    public function canBeImpersonated(): bool { return true; }

PHP . $body));
    useAsCapellAccounts($model);

    return $model;
}

it('does not start while someone is already acting as another person', function (): void {
    $model = modelThatAllowsEveryone();
    $helper = supportPerson($model);
    $trainer = supportPerson($model, 'trainer@example.test');
    $staff = personOf($model, 'staff@example.test');
    expectAllowed($helper, $trainer);

    Livewire::test(ListUsers::class)->assertTableActionHidden('impersonate', $staff);
    expect(Impersonate::make()->impersonate($staff))->toBeFalse()
        ->and(auth()->id())->toBe($trainer->getKey())
        ->and(session('impersonated_by'))->toBe($helper->getKey());
});

it('does not offer someone their own account', function (): void {
    $helper = supportPerson(modelThatAllowsEveryone());

    expectRefused($helper, $helper, 'they are already signed in');
});

it('offers a deleted person only when the application asks for it', function (): void {
    $model = modelThatAllowsEveryone("    public function trashed(): bool { return \$this->email === 'gone@example.test'; }");
    $helper = supportPerson($model);
    $gone = personOf($model, 'gone@example.test');

    expectRefused($helper, $gone, 'they are deleted');

    config()->set('filament-impersonate.allow_soft_deleted', true);
    expectAllowed($helper, $gone);
});

it('counts a role held for the whole account in a panel of the application, and not one held on a site', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser(HOUSE_RULES))->class;
    useAsCapellAccounts($model);
    $onSite = supportPerson($model);
    $permission = Permission::findOrCreate(CapellPermission::ImpersonateUsers->name(), 'web');
    // A panel of the application has no selected site.
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    $role = Role::findOrCreate('support', 'web')->givePermissionTo($permission);
    [$account, $member] = array_map(static function (string $email) use ($model): User {
        $user = new $model;
        $user->forceFill(['name' => 'Someone', 'email' => $email, 'password' => 'secret'])->save();

        return $user;
    }, ['account@example.test', 'member@example.test']);
    resolve(UserAccess::class)->assignGlobally($account, $role);

    test()->actingAs($onSite->refresh(), 'web');
    expect(Impersonate::make()->impersonate($member))->toBeFalse();

    test()->actingAs($account->refresh(), 'web');
    expect(Impersonate::make()->impersonate($member))->toBeTruthy()
        ->and(auth()->id())->toBe($member->getKey());
});

it('leaves a manager of the application in place', function (): void {
    $manager = new class extends ImpersonateManager {};
    app()->scoped(ImpersonateManager::class, static fn (): ImpersonateManager => $manager);

    expect(resolve(ImpersonateManager::class))->toBe($manager);

    app()->scoped(ImpersonateManager::class);

    expect(resolve(ImpersonateManager::class))->toBeInstanceOf(GuardedImpersonateManager::class);
});

it('leaves code of the application that starts it for models with the trait as it was', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser())->class;
    useAsCapellAccounts($model);
    $visitor = personOf($model, 'visitor@example.test');
    $staff = personOf($model, 'staff@example.test');
    test()->actingAs($visitor, 'web');

    expect(Impersonation::enter($visitor, $staff, 'web'))->toBeTrue()
        ->and(auth()->id())->toBe($staff->getKey());
});

it('hands over a sign-in link only when both rules allow acting as the person', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser(HOUSE_RULES))->class;
    useAsCapellAccounts($model);
    $staff = personOf($model, 'staff@example.test');
    $hidden = static function (User $actor, User $target): void {
        test()->actingAs($actor, 'web');
        Livewire::test(ListUsers::class)->assertTableActionHidden('copy-sign-in-link', $target);
    };

    $hidden(personOf($model, 'visitor@example.test', ['ViewAny:User', 'Update:User']), $staff);
    $hidden(supportPerson($model, 'trainee@example.test'), $staff);
    $hidden(supportPerson($model, 'newcomer@example.test'), $staff);
    $hidden($helper = supportPerson($model), personOf($model, 'director@example.test'));
    // Acting as them would be allowed, changing their account is not.
    $hidden(personOf($model, 'reader@example.test', [CapellPermission::ImpersonateUsers->name(), 'ViewAny:User']), $staff);

    test()->actingAs($helper, 'web');
    Livewire::test(ListUsers::class)->assertTableActionVisible('copy-sign-in-link', $staff);
});

it('leaves impersonation in a panel of the application alone in an embedded install', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser(HOUSE_RULES))->class;
    useAsCapellAccounts($model);
    config()->set('capell.install.mode', 'embedded');
    $visitor = personOf($model, 'visitor@example.test');
    $staff = personOf($model, 'staff@example.test');
    test()->actingAs($visitor, 'web');

    // Capell's own button is not on the panel there. Were it added, it would still ask both.
    $capell = array_find(UserAccountActions::actions(), static fn (Action $action): bool => $action instanceof ImpersonateAction);
    throw_unless($capell instanceof ImpersonateAction, RuntimeException::class, 'Expected the Users screen to have an impersonation action.');

    expect($capell->impersonate($staff))->toBeFalse()
        ->and(Impersonate::make()->impersonate(personOf($model, 'director@example.test')))->toBeFalse()
        ->and(Impersonate::make()->impersonate($staff))->toBeTruthy()
        ->and(session('impersonated_by'))->toBe($visitor->getKey());
});

it('keeps the rule of a model with the trait in an embedded install', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser())->class;
    useAsCapellAccounts($model);
    config()->set('capell.install.mode', 'embedded');
    $staff = personOf($model, 'staff@example.test');
    test()->actingAs(personOf($model, 'visitor@example.test'), 'web');

    expect(Impersonate::make()->impersonate($staff))->toBeFalse();

    test()->actingAs($helper = supportPerson($model), 'web');

    expect(Impersonate::make()->impersonate(supportPerson($model, 'colleague@example.test')))->toBeFalse()
        ->and(Impersonate::make()->impersonate($staff))->toBeTruthy()
        ->and(session('impersonated_by'))->toBe($helper->getKey());
});
