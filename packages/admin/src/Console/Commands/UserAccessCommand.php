<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Actions\Auth\IssueAdminLoginLinkAction;
use Capell\Admin\Enums\AdminLoginLinkRefusal;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Core\Actions\Install\GrantInstallUserAdminAccessAction;
use Capell\Core\Support\Install\NullProgressReporter;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A developer tool for the first person in, and for getting back in: it creates an
 * administrator when nobody has the address yet, then prints a one-time sign-in link.
 * Everyone else joins through "Invite someone" in the admin. The link is written to
 * standard output only, never logged.
 */
final class UserAccessCommand extends Command
{
    protected $description = 'Create an administrator, or sign an existing user back in, with a one-time link';

    protected $signature = 'capell:user
        {email : The email address of the person}
        {--name= : Their name, when the command creates them}';

    public function handle(): int
    {
        if (! AdminLoginLinks::enabled()) {
            $this->components->error((string) __('capell-admin::login_links.command.disabled'));

            return self::FAILURE;
        }

        $email = trim((string) $this->argument('email'));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->components->error((string) __('capell-admin::login_links.command.invalid_email', ['email' => $email]));

            return self::FAILURE;
        }

        $panel = AdminLoginLinks::panel();
        $provider = AdminLoginLinks::userProvider($panel);
        $user = $provider->retrieveByCredentials(['email' => $email]);

        if (! $user instanceof Authenticatable) {
            if (! $provider instanceof EloquentUserProvider) {
                $this->components->error((string) __('capell-admin::login_links.command.cannot_create', ['email' => $email]));

                return self::FAILURE;
            }

            $user = $this->createAdministrator($provider->createModel(), $email);
            GrantInstallUserAdminAccessAction::run($user, new NullProgressReporter);
            $this->components->info((string) __('capell-admin::login_links.command.user_created', ['email' => $email]));
        }

        $refusal = AdminLoginLinks::refusalFor($user, $panel);

        if ($refusal instanceof AdminLoginLinkRefusal) {
            $this->components->error($refusal->message());

            return self::FAILURE;
        }

        $url = IssueAdminLoginLinkAction::run($user, $panel);

        $this->components->info((string) __('capell-admin::login_links.command.created', [
            'email' => $email,
            'minutes' => AdminLoginLinks::expiresInMinutes(),
        ]));
        $this->line($url);

        return self::SUCCESS;
    }

    private function createAdministrator(Model $model, string $email): Model&Authenticatable
    {
        $name = $this->option('name');

        $model->forceFill([
            'name' => is_string($name) && trim($name) !== '' ? trim($name) : Str::of($email)->before('@')->headline()->toString(),
            'email' => $email,
            // Nobody knows this password; they sign in with the link and may set their own.
            'password' => Str::password(48),
        ])->save();

        assert($model instanceof Authenticatable);

        return $model;
    }
}
