<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Actions\Install\ResolveUserModelInstructionsAction;
use Capell\Core\Actions\Install\RunInstallPreflightChecksAction;
use Capell\Core\Data\Install\UserModelInstructionsData;
use Capell\Core\Data\InstallInputData;
use Capell\Tests\Fixtures\Models\User;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Traits\HasRoles;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/capell-user-instructions-' . bin2hex(random_bytes(6));
    File::makeDirectory($this->directory);
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

/** Declares a User model of its own namespace from the source and makes it the application's. */
function useApplicationUserModel(string $directory, string $source): string
{
    $namespace = 'AcmeUsers' . bin2hex(random_bytes(6));
    $path = $directory . '/' . $namespace . '.php';
    File::put($path, str_replace('namespace App\\Models;', 'namespace ' . $namespace . ';', $source));
    require $path;
    config()->set('auth.providers.users.model', $namespace . '\\User');

    return $namespace . '\\User';
}

function starterKitUserSource(string $implements = ' implements MustVerifyEmail'): string
{
    return <<<PHP
<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable{$implements}
{
    use Notifiable;

    public function initials(): string
    {
        return 'AB';
    }
}
PHP;
}

it('names the lines a User model with its own code needs, and is satisfied once they are pasted', function (string $implements, string $classLine): void {
    $source = starterKitUserSource($implements);
    useApplicationUserModel($this->directory, $source);

    $instructions = ResolveUserModelInstructionsAction::run(['capell-app/admin']);

    // The admin package is already here, so there is nothing to download first.
    expect($instructions)->toBeInstanceOf(UserModelInstructionsData::class)
        ->and($instructions->lines)->toContain('    ' . $classLine)
        ->and($instructions->lines)->not->toContain(__('capell-core::install.user_model.download'));

    // Follow the instructions to the letter: replace the class line, then paste the rest at the top of the body.
    $start = (int) array_search(__('capell-core::install.user_model.body'), $instructions->lines, true);
    $end = (int) array_search(__('capell-core::install.user_model.rerun'), $instructions->lines, true);
    $body = implode("\n", array_slice($instructions->lines, $start + 1, $end - $start - 1));
    $model = useApplicationUserModel($this->directory, str_replace(
        'class User extends Authenticatable' . $implements . "\n{\n",
        $classLine . "\n{\n" . $body . "\n",
        $source,
    ));

    expect(is_a($model, FilamentUser::class, true))->toBeTrue()
        ->and(class_uses_recursive($model))->toHaveKey(HasRoles::class)
        ->and(new ReflectionMethod($model, 'getActivitylogOptions')->invoke(new $model)->logName)->toBe('user')
        ->and(ResolveUserModelInstructionsAction::run(['capell-app/admin']))->toBeNull();
})->with([
    'interfaces already' => [' implements MustVerifyEmail, \JsonSerializable', 'class User extends Authenticatable implements MustVerifyEmail, \JsonSerializable, \Filament\Models\Contracts\FilamentUser'],
    'no interface' => ['', 'class User extends Authenticatable implements \Filament\Models\Contracts\FilamentUser'],
    'an interface in a comment' => [' // implements MustVerifyEmail', 'class User extends Authenticatable implements \Filament\Models\Contracts\FilamentUser'],
]);

it('asks for nothing when the admin is not installed, or joins a panel the application already runs', function (): void {
    useApplicationUserModel($this->directory, starterKitUserSource());

    expect(ResolveUserModelInstructionsAction::run(['capell-app/core']))->toBeNull();

    config()->set('capell.install.mode', 'embedded');
    expect(ResolveUserModelInstructionsAction::run(['capell-app/admin']))->toBeNull();
});

it('leaves activity logging the application already has alone', function (): void {
    useApplicationUserModel($this->directory, str_replace('use Notifiable;', 'use Notifiable; public function getActivitylogOptions(): array { return []; }', starterKitUserSource()));

    expect(implode("\n", ResolveUserModelInstructionsAction::run(['capell-app/admin'])->lines))
        ->toContain('HasRoles')
        ->not->toContain('LogsActivity');
});

it('fails the first install step, which the browser installer also runs, with the same lines', function (): void {
    useApplicationUserModel($this->directory, starterKitUserSource());
    $report = resolve(RunInstallPreflightChecksAction::class)->report(new InstallInputData(
        siteUrl: 'https://example.test',
        packages: ['capell-app/admin'],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
    ));
    $check = collect($report->blockingChecks())->firstWhere('key', 'user-model');

    expect($check?->remediation)->toContain('use \\' . HasRoles::class . ';');
});

it('does not load a User model the install is about to edit', function (): void {
    $basePath = base_path();
    app()->setBasePath($this->directory);
    File::ensureDirectoryExists($this->directory . '/app/Models');
    File::put($this->directory . '/app/Models/User.php', str_replace(
        [' implements MustVerifyEmail', "    use Notifiable;\n\n    public function initials(): string\n    {\n        return 'AB';\n    }\n"],
        ['', "    use Notifiable;\n"],
        starterKitUserSource(),
    ));
    config()->set('auth.providers.users.model', 'App\\Models\\User');
    $asked = [];
    $loader = static function (string $class) use (&$asked): void {
        $asked[] = $class;
    };
    spl_autoload_register($loader, prepend: true);

    try {
        expect(ResolveUserModelInstructionsAction::run(['capell-app/admin']))->toBeNull()
            ->and($asked)->not->toContain('App\\Models\\User');
    } finally {
        spl_autoload_unregister($loader);
        app()->setBasePath($basePath);
    }
});

it('gives lines that load beside a trait with methods of the same names', function (): void {
    $trait = <<<'PHP'
trait OpensTheOffice
{
    public function canAccessPanel(\Filament\Panel $panel): bool { return $this->email === 'boss@example.test'; }

    public function canImpersonate(): bool { return true; }

    public function hasRole($roles, ?string $guard = null): bool { throw new \LogicException('The admin needs its own version.'); }
}

trait OpensTheWarehouse
{
    public function canImpersonate(): bool { return true; }
}

PHP;
    $source = str_replace(['class User', 'use Notifiable;'], [$trait . 'class User', 'use Notifiable, OpensTheOffice, OpensTheWarehouse { OpensTheOffice::canImpersonate insteadof OpensTheWarehouse; }'], starterKitUserSource());
    useApplicationUserModel($this->directory, $source);
    $lines = ResolveUserModelInstructionsAction::run(['capell-app/admin'])->lines;

    $classLine = 'class User extends Authenticatable implements MustVerifyEmail';
    $start = (int) array_search(__('capell-core::install.user_model.body'), $lines, true);
    $end = (int) array_search(__('capell-core::install.user_model.rerun'), $lines, true);
    // The lines name the traits as the first model declared them, so the pasted copy keeps that namespace.
    preg_match('/insteadof \\\\(AcmeUsers\w+)\\\\/', implode("\n", $lines), $matches);
    $body = implode("\n", array_slice($lines, $start + 1, $end - $start - 1));
    $pasted = str_replace($classLine . "\n{\n", $classLine . ", \\Filament\\Models\\Contracts\\FilamentUser\n{\n" . $body . "\n", $source);
    $path = $this->directory . '/Pasted.php';
    $namespace = 'AcmeUsers' . bin2hex(random_bytes(6));
    File::put($path, str_replace(['namespace App\\Models;', $matches[1] ?? 'none'], ['namespace ' . $namespace . ';', $namespace], $pasted));
    require $path;
    $model = $namespace . '\\User';
    config()->set('auth.providers.users.model', $model);
    /** @var User $user */
    $user = new $model;
    $user->setRelation('roles', $user->newCollection());

    expect($matches)->not->toBe([])
        ->and($user->canImpersonate())->toBeFalse()
        ->and($user->hasRole('missing'))->toBeFalse()
        ->and($user->forceFill(['email' => 'boss@example.test'])->canAccessPanel(Panel::make()))->toBeTrue()
        ->and($user->forceFill(['email' => 'other@example.test'])->canAccessPanel(Panel::make()))->toBeFalse()
        ->and(ResolveUserModelInstructionsAction::run(['capell-app/admin']))->toBeNull();
});

/**
 * A model whose trait has the methods given, as it is once the printed lines are pasted into it.
 *
 * @return array{0: string, 1: string}
 */
function pastedUserModel(string $directory, string $methods): array
{
    $source = str_replace(
        ['class User', 'use Notifiable;'],
        ["trait HouseRules\n{\n" . $methods . "\n}\n\nclass User", 'use Notifiable, HouseRules;'],
        starterKitUserSource(),
    );
    $first = str_replace('\\User', '', useApplicationUserModel($directory, $source));
    $lines = ResolveUserModelInstructionsAction::run(['capell-app/admin'])->lines;
    $start = (int) array_search(__('capell-core::install.user_model.body'), $lines, true);
    $end = (int) array_search(__('capell-core::install.user_model.rerun'), $lines, true);
    $body = str_replace($first . '\\', 'App\\Models\\', implode("\n", array_slice($lines, $start + 1, $end - $start - 1)));
    $pasted = str_replace("implements MustVerifyEmail\n{\n", "implements MustVerifyEmail, \\Filament\\Models\\Contracts\\FilamentUser\n{\n" . $body . "\n", $source);
    $namespace = 'AcmeUsers' . bin2hex(random_bytes(6));
    $path = $directory . '/' . $namespace . '.php';
    File::put($path, str_replace(['namespace App\\Models;', '\\App\\Models\\'], ['namespace ' . $namespace . ';', '\\' . $namespace . '\\'], $pasted));
    require $path;
    config()->set('auth.providers.users.model', $namespace . '\\User');

    return [implode("\n", $lines), $namespace . '\\User'];
}

it('keeps the rules of the application about who may be impersonated beside its own', function (bool $own, bool $capell): void {
    [, $model] = pastedUserModel($this->directory, <<<'PHP'
    public function canImpersonate(): bool { return $this->email !== 'trainee@example.test'; }

    public function canBeImpersonated(?User $actor = null): bool { return $actor?->email !== 'trainee@example.test' && $this->email !== 'director@example.test'; }
PHP);
    Relation::morphMap(['acme-user' => $model]);
    $permission = Permission::findOrCreate(CapellPermission::ImpersonateUsers->name(), 'web');
    $person = static function (string $email, bool $allowed) use ($model, $permission) {
        /** @var User $user */
        $user = new $model;
        $user->forceFill(['name' => 'Someone', 'email' => $email, 'password' => 'secret'])->save();

        return $allowed ? $user->givePermissionTo($permission) : $user;
    };
    // Capell lets people with the permission act as others, and nobody act as them.
    $actor = $person($own ? 'helper@example.test' : 'trainee@example.test', $capell);
    $target = $person($own ? 'staff@example.test' : 'director@example.test', ! $capell);

    expect($actor->canImpersonate())->toBe($own && $capell)
        ->and($target->canBeImpersonated($actor))->toBe($own && $capell)
        ->and(ResolveUserModelInstructionsAction::run(['capell-app/admin']))->toBeNull();
})->with([
    'both allow it' => [true, true],
    'only the application allows it' => [true, false],
    'only Capell allows it' => [false, true],
]);

it('says which rules stop applying when a method cannot be kept beside its own', function (): void {
    [$lines, $model] = pastedUserModel($this->directory, <<<'PHP'
    public function canBeImpersonated(string $reason): bool { return $reason === 'support'; }
PHP);

    expect($lines)->toContain(__('capell-core::install.user_model.replaces', ['methods' => 'canBeImpersonated']))
        ->and(method_exists($model, 'canBeImpersonated'))->toBeTrue();
});
