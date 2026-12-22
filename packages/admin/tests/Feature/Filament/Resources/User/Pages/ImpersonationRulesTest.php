<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Actions\Users\ImpersonateAction;
use Capell\Admin\Filament\Resources\Users\Actions\UserAccountActions;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Models\Concerns\HasImpersonation;
use Capell\Admin\Policies\RolePolicy;
use Capell\Admin\Policies\UserPolicy;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Support\PrintedUserModel;
use Filament\Actions\Action;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Facades\Impersonation;

uses()->group('user');

/*
 * Who may act as someone else is decided twice: by Capell, and by the application when its User model has a rule.
 * Everything here goes through the button on the Users screen or the action a forged request would reach, as the
 * person who is signed in. Nothing calls the rules by hand.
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

    // A forged request reaches the action without the button.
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

it('leaves accounts that are not Capell accounts to the application', function (): void {
    $model = PrintedUserModel::paste(test()->directory, applicationUser(HOUSE_RULES . "\n}\n\nclass Customer extends Authenticatable\n{\n    protected \$table = 'users';\n\n    public function canBeImpersonated(): bool { return \$this->email !== 'private@example.test'; }"))->class;
    useAsCapellAccounts($model);
    $customer = str_replace('\\User', '\\Customer', $model);
    throw_unless(is_a($customer, User::class, true), RuntimeException::class, 'Expected a customer model.');
    Relation::morphMap([$customer => $customer]);
    $make = static function (string $email) use ($customer): User {
        $person = new $customer;
        $person->forceFill(['name' => 'Customer', 'email' => $email, 'password' => 'secret'])->save();

        return $person;
    };
    test()->actingAs(personOf($model, 'visitor@example.test'), 'web');

    expect(Impersonate::make()->impersonate($make('private@example.test')))->toBeFalse()
        ->and(Impersonate::make()->impersonate($make('shopper@example.test')))->toBeTruthy()
        ->and(Impersonation::isImpersonating())->toBeTrue();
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
