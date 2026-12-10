<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install\Cli;

use Capell\Core\Data\NewUserData;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

use function Laravel\Prompts\search;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use Symfony\Component\Console\Command\Command as CommandAlias;

final class InstallUserPrompter
{
    private const string CreateAdminUserOption = '__create_admin_user__';

    private const string UseExistingAdminUserOption = 'existing';

    /** The email of the new administrator whose password this prompter generated, if any. */
    private ?string $generatedPasswordEmail = null;

    /**
     * @param  Closure(string): void  $writeError
     * @param  Closure(string, array<string, mixed>): void  $logDebug
     * @param  Closure(string, string): void  $requireInteractiveOrFail
     */
    public function __construct(
        private readonly Closure $writeError,
        private readonly Closure $logDebug,
        private readonly Closure $requireInteractiveOrFail,
    ) {}

    /**
     * When install generated the administrator's password, the person signs in with a one-time link instead,
     * so the install summary needs to know which account to issue it for.
     */
    public function generatedPasswordEmailFor(?NewUserData $user): ?string
    {
        return $user instanceof NewUserData && $user->email === $this->generatedPasswordEmail ? $user->email : null;
    }

    /** @return array{?int, ?NewUserData, ?int} */
    public function resolveUserInput(
        ?string $userEmailOption,
        ?NewUserData $newUserOption,
        bool $freshInstall,
        bool $useFreshDemoDefaults,
    ): array {
        /** @var class-string<User> $userModel */
        $userModel = config('auth.providers.users.model');
        $userTable = (new $userModel)->getTable();

        if ($newUserOption instanceof NewUserData) {
            return [null, $newUserOption, null];
        }

        if ($freshInstall && $useFreshDemoDefaults) {
            return [null, $this->defaultDemoAdminUser(), null];
        }

        if (! Schema::hasTable($userTable)) {
            if ($userEmailOption !== null) {
                ($this->writeError)('User table not found: ' . $userTable);

                return [null, null, CommandAlias::FAILURE];
            }

            return [null, $this->promptForNewUser(), null];
        }

        if ($userEmailOption !== null) {
            $user = $userModel::query()->where('email', $userEmailOption)->first();
            if ($user === null) {
                ($this->writeError)('User not found: ' . $userEmailOption);

                return [null, null, CommandAlias::FAILURE];
            }

            return [$user->getKey(), null, null];
        }

        if ($freshInstall) {
            return [null, $this->promptForNewUser(), null];
        }

        $totalUsers = $userModel::query()->count();

        if ($totalUsers === 0) {
            return [null, $this->promptForNewUser(), null];
        }

        $this->requireInteractiveOrFail(
            'Admin user',
            'Pass --admin-email=<email>.',
        );

        $adminUserMode = select(
            label: 'Which admin user should we use?',
            options: [
                self::UseExistingAdminUserOption => 'Use an existing user',
                self::CreateAdminUserOption => 'Create a new admin user',
            ],
            default: self::UseExistingAdminUserOption,
        );

        if ($adminUserMode === self::CreateAdminUserOption) {
            return [null, $this->promptForNewUser(), null];
        }

        $selectedUser = search(
            label: 'Search for an existing admin user',
            options: fn (string $search): array => $this->existingUserOptions($userModel, $search),
            validate: fn (int|string|null $value): ?string => $this->validateInstallUserSelection($value, $userTable),
        );

        return [(int) $selectedUser, null, null];
    }

    /**
     * The account named with --admin-email gets a generated password and signs in with a one-time link,
     * so no known credential is ever created. Without an email, the installer's configured account is used.
     */
    public function newUserFromAdminEmail(mixed $email): ?NewUserData
    {
        if (is_string($email) && trim($email) !== '') {
            throw_if(
                filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false,
                InvalidArgumentException::class,
                'Pass a valid email address with --admin-email.',
            );

            return $this->passwordlessUser(trim($email));
        }

        return $this->newUserFromInstallerConfig();
    }

    /**
     * @param  class-string<User>  $userModel
     * @return array<int|string, string>
     */
    public function existingUserOptions(string $userModel, string $search): array
    {
        return $userModel::query()
            ->when(mb_strlen($search) > 0, fn (Builder $query) => $query->whereAny(['name', 'email'], 'like', $search . '%'))
            ->limit(10)
            ->select(['id', 'name', 'email'])
            ->get()
            ->mapWithKeys(fn (User $user): array => [
                $user->getKey() => sprintf('%s <%s>', $user->name, $user->email),
            ])
            ->all();
    }

    public function validateInstallUserSelection(int|string|null $value, string $userTable): ?string
    {
        if ($value === self::CreateAdminUserOption) {
            return null;
        }

        if (! is_int($value) && ! ctype_digit((string) $value)) {
            return 'Select an existing user or create a new admin user.';
        }

        return Schema::hasTable($userTable) && DB::table($userTable)->where('id', (int) $value)->exists()
            ? null
            : 'The selected user does not exist.';
    }

    private function newUserFromInstallerConfig(): ?NewUserData
    {
        $configured = config('capell-installer.admin_user');
        if (! is_array($configured)) {
            $configured = config('capell.install.admin_user', []);
        }

        if (! is_array($configured)) {
            return null;
        }

        $name = $this->stringConfigValue($configured['name'] ?? null);
        $email = $this->stringConfigValue($configured['email'] ?? null);
        $password = $this->stringConfigValue($configured['password'] ?? null);

        if ($name === '' || $email === '' || $password === '') {
            return null;
        }

        return new NewUserData(name: $name, email: $email, password: $password);
    }

    private function promptForNewUser(): NewUserData
    {
        $this->requireInteractiveOrFail(
            'Admin user',
            'Pass --admin-email=<email>.',
        );

        $email = text(label: 'Email', required: true, validate: ['email' => 'email'], hint: 'Your Capell account. Install ends with a link to sign in.');

        return $this->passwordlessUser($email);
    }

    private function passwordlessUser(string $email, ?string $name = null): NewUserData
    {
        $this->generatedPasswordEmail = $email;

        return new NewUserData(name: $name ?? $this->nameFromEmail($email), email: $email, password: Str::password(40));
    }

    private function nameFromEmail(string $email): string
    {
        $name = Str::of(Str::before($email, '@'))->replace(['.', '_', '-', '+'], ' ')->squish()->title()->toString();

        return $name !== '' ? $name : $email;
    }

    private function defaultDemoAdminUser(): NewUserData
    {
        ($this->logDebug)('using default fresh demo admin user', [
            'email' => 'admin@example.test',
        ]);

        $defaults = FreshInstallDefaults::adminUser();

        return $this->passwordlessUser($defaults->email, $defaults->name);
    }

    private function requireInteractiveOrFail(string $requirement, string $hint): void
    {
        ($this->requireInteractiveOrFail)($requirement, $hint);
    }

    private function stringConfigValue(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
