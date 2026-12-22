<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\ResolveUserModelInstructionsAction;
use Capell\Core\Actions\Install\RunInstallPreflightChecksAction;
use Capell\Core\Data\Install\UserModelInstructionsData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Support\Install\Patches\UserModelPatch;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\PrintedUserModel;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Traits\HasRoles;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/capell-user-instructions-' . bin2hex(random_bytes(6));
    File::makeDirectory($this->directory);
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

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
    PrintedUserModel::declare($this->directory, $source);

    $instructions = ResolveUserModelInstructionsAction::run(['capell-app/admin']);

    // The admin package is already here, so there is nothing to download first.
    expect($instructions)->toBeInstanceOf(UserModelInstructionsData::class)
        ->and($instructions->lines)->toContain('    ' . $classLine)
        ->and($instructions->lines)->not->toContain(__('capell-core::install.user_model.download'));

    $model = PrintedUserModel::paste($this->directory, $source)->class;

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
    PrintedUserModel::declare($this->directory, starterKitUserSource());

    expect(ResolveUserModelInstructionsAction::run(['capell-app/core']))->toBeNull();

    config()->set('capell.install.mode', 'embedded');
    expect(ResolveUserModelInstructionsAction::run(['capell-app/admin']))->toBeNull();
});

it('leaves activity logging the application already has alone', function (): void {
    PrintedUserModel::declare($this->directory, str_replace('use Notifiable;', 'use Notifiable; public function getActivitylogOptions(): array { return []; }', starterKitUserSource()));

    expect(implode("\n", ResolveUserModelInstructionsAction::run(['capell-app/admin'])->lines))
        ->toContain('HasRoles')
        ->not->toContain('LogsActivity');
});

it('fails the first install step, which the browser installer also runs, with the same lines', function (): void {
    PrintedUserModel::declare($this->directory, starterKitUserSource());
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
    $source = str_replace(['class User', 'use Notifiable;'], [<<<'PHP'
trait OpensTheOffice
{
    public function canAccessPanel(\Filament\Panel $panel): bool { return $this->email === 'boss@example.test'; }

    public function hasRole($roles, ?string $guard = null): bool { throw new \LogicException('The admin needs its own version.'); }
}

trait OpensTheWarehouse
{
    public function hasRole($roles, ?string $guard = null): bool { throw new \LogicException('The admin needs its own version.'); }
}

class User
PHP, 'use Notifiable, OpensTheOffice, OpensTheWarehouse { OpensTheOffice::hasRole insteadof OpensTheWarehouse; }'], starterKitUserSource());
    $printed = PrintedUserModel::paste($this->directory, $source);
    /** @var User $user */
    $user = new $printed->class;
    $user->setRelation('roles', $user->newCollection());

    expect(implode("\n", $printed->lines))->toContain(__('capell-core::install.user_model.replaces', ['methods' => 'hasRole']))
        ->and($user->hasRole('missing'))->toBeFalse()
        ->and($user->forceFill(['email' => 'boss@example.test'])->canAccessPanel(Panel::make()))->toBeTrue()
        ->and($user->forceFill(['email' => 'other@example.test'])->canAccessPanel(Panel::make()))->toBeFalse()
        ->and(ResolveUserModelInstructionsAction::run(['capell-app/admin']))->toBeNull();
});

/*
 * What happens to the rule when someone impersonates is tested through the Users screen, in the admin package's
 * ImpersonationRulesTest.
 */
it('leaves a rule about impersonation as the application wrote it, and offers its own only where there is none', function (string $before, string $extends, string $body, bool $offered): void {
    $source = str_replace(
        ['class User extends Authenticatable', 'use Notifiable;'],
        [$before . "\n\nclass User extends " . $extends, "use Notifiable;\n" . $body],
        starterKitUserSource(),
    );
    $printed = PrintedUserModel::paste($this->directory, $source);

    expect(array_key_exists(UserModelPatch::IMPERSONATION_TRAIT, class_uses_recursive($printed->class)))->toBe($offered)
        ->and(implode("\n", $printed->lines))->not->toContain('anImpersonate')
        ->and(implode("\n", $printed->lines))->not->toContain('anBeImpersonated')
        ->and(ResolveUserModelInstructionsAction::run(['capell-app/admin']))->toBeNull();

    if (! $offered) {
        $method = new ReflectionClass($printed->class)->hasMethod('canImpersonate') ? 'canImpersonate' : 'canBeImpersonated';
        $answer = static fn (string $email): mixed => new ReflectionMethod($printed->class, $method)->invoke(new $printed->class()->forceFill(['email' => $email]));

        expect($answer('helper@example.test'))->toBeTruthy()
            ->and($answer('other@example.test'))->toBeFalsy();
    }
})->with(function (): iterable {
    $rule = static fn (string $signature): string => $signature . ' { return $this->email === "helper@example.test"; }';
    $asks = $rule('public function canImpersonate(): bool');
    $asked = $rule('public function canBeImpersonated(?Authenticatable $actor = null)');

    yield 'none' => ['', 'Authenticatable', '', true];
    yield 'in the class' => ['', 'Authenticatable', $asks, false];
    yield 'only about who may be impersonated' => ['', 'Authenticatable', $asked, false];
    yield 'in a trait' => ['trait HouseRules { ' . $asks . ' }', 'Authenticatable', 'use HouseRules;', false];
    yield 'in a trait of a trait' => ['trait HouseRules { ' . $asks . ' } trait OfficeRules { use HouseRules; }', 'Authenticatable', 'use OfficeRules;', false];
    yield 'in a trait, with a second name' => ['trait HouseRules { ' . $asks . ' }', 'Authenticatable', 'use HouseRules { canImpersonate as mayHelp; }', false];
    yield 'in a parent class' => ['class Member extends Authenticatable { ' . $asks . ' }', 'Member', '', false];
    yield 'in a trait of a parent class' => ['trait HouseRules { ' . $asked . ' } class Member extends Authenticatable { use HouseRules; }', 'Member', '', false];
    yield 'final in a parent class' => ['class Member extends Authenticatable { final ' . $asks . ' }', 'Member', '', false];
    yield 'private in a parent class' => ['class Member extends Authenticatable { ' . $rule('private function canImpersonate(): bool') . ' }', 'Member', '', false];
    yield 'of another type in a parent class' => ['class Member extends Authenticatable { public function canImpersonate(): int { return (int) ($this->email === "helper@example.test"); } }', 'Member', '', false];
});
