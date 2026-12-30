<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Actions\Auth\IssueAdminLoginLinkAction;
use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Enums\AdminLoginLinkRefusal;
use Capell\Admin\Filament\Pages\Auth\SignInWithLink;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Core\Actions\Install\GrantInstallUserAdminAccessAction;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Install\NullProgressReporter;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LogicException;

/**
 * A developer tool for the first person in, and for getting back in: it prints a one-time
 * sign-in link for an existing person, and with --create first adds an administrator
 * when nobody has the address yet.
 * Everyone else joins through "Invite someone" in the admin. The link is written to
 * standard output only, never logged.
 */
final class UserAccessCommand extends Command
{
    protected $description = 'Create an administrator, or sign an existing user back in, with a one-time link';

    protected $signature = 'capell:user
        {email : The email address of the person}
        {--create : Add them as an administrator with full access when nobody has the address}
        {--name= : Their name, when the command creates them}
        {--remember : Keep them signed in on the browser that opens the link}';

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

        // A panel the application already had keeps its own sign-in, so it has no page that a link could open.
        // Checked before anything is created: an account made here would have no way in.
        if (InstallMode::isEmbedded()) {
            $this->components->error((string) __('capell-admin::login_links.command.own_sign_in'));

            return self::FAILURE;
        }

        $panel = AdminLoginLinks::panel();

        if (! $this->hasPageForLinks($panel)) {
            $this->components->error((string) __('capell-admin::login_links.command.own_sign_in'));

            return self::FAILURE;
        }

        $provider = AdminLoginLinks::userProvider($panel);
        $user = $provider->retrieveByCredentials(['email' => $email]);

        if (! $user instanceof Authenticatable) {
            if (! $this->option('create')) {
                $this->components->error((string) __('capell-admin::login_links.command.not_found', ['email' => $email]));

                return self::FAILURE;
            }

            if (! $provider instanceof EloquentUserProvider) {
                $this->components->error((string) __('capell-admin::login_links.command.cannot_create', ['email' => $email]));

                return self::FAILURE;
            }

            // A mistyped address must not become an administrator in production without a second look.
            if (app()->isProduction() && $this->input->isInteractive()
                && ! $this->confirm((string) __('capell-admin::login_links.command.confirm_create', ['email' => $email]), false)) {
                $this->components->warn((string) __('capell-admin::login_links.command.not_created'));

                return self::FAILURE;
            }

            $user = $this->createAdministrator($provider->createModel(), $email);

            if (! $user instanceof Authenticatable) {
                $this->components->error((string) __('capell-admin::login_links.command.create_failed', ['email' => $email]));

                return self::FAILURE;
            }

            $this->components->info((string) __('capell-admin::login_links.command.user_created', ['email' => $email]));
        }

        $refusal = AdminLoginLinks::refusalFor($user, $panel);

        if ($refusal instanceof AdminLoginLinkRefusal) {
            $this->components->error($refusal->message());

            return self::FAILURE;
        }

        $url = IssueAdminLoginLinkAction::run($user, $panel, remember: (bool) $this->option('remember'));

        $this->components->info((string) __('capell-admin::login_links.command.created', [
            'email' => $email,
            'minutes' => AdminLoginLinks::expiresInMinutes(),
        ]));
        $this->line($url);

        return self::SUCCESS;
    }

    /**
     * Whether the panel has the page that a link opens. A panel with several addresses needs one chosen first:
     * outside a request Filament cannot tell which is meant, so the site's own address is used where it is one of them.
     */
    private function hasPageForLinks(Panel $panel): bool
    {
        $domains = array_values($panel->getDomains());

        if (count($domains) > 1) {
            $host = parse_url((string) config('app.url'), PHP_URL_HOST);
            Filament::setCurrentDomain(is_string($host) && in_array($host, $domains, true) ? $host : $domains[0]);
        }

        return Route::has($panel->generateRouteName(SignInWithLink::ROUTE_NAME));
    }

    /**
     * Create the account and give it admin access together: if the access cannot be given,
     * the account is not kept.
     */
    private function createAdministrator(Model $model, string $email): ?Authenticatable
    {
        $name = $this->option('name');
        $panel = AdminLoginLinks::panel();

        try {
            return DB::connection($model->getConnectionName())->transaction(static function () use ($model, $email, $name, $panel): Authenticatable {
                $model->forceFill([
                    'name' => is_string($name) && trim($name) !== '' ? trim($name) : Str::of($email)->before('@')->headline()->toString(),
                    'email' => $email,
                    // Nobody knows this password; they sign in with the link and may set their own.
                    'password' => Str::password(48),
                ])->save();

                GrantInstallUserAdminAccessAction::run($model, new NullProgressReporter);

                $model->refresh();

                // The super admin role stands under the default guard. A panel with a guard of its own asks for the sign-in role there.
                if ($model instanceof FilamentUser && ! $model->canAccessPanel($panel)) {
                    GrantPanelAccessAction::run($model);
                }

                // The grant reports its own failures quietly, so check the result before keeping the account.
                throw_unless(
                    $model instanceof Authenticatable && $model instanceof FilamentUser && $model->canAccessPanel($panel),
                    LogicException::class,
                    'The new account did not get admin access.',
                );

                return $model;
            });
        } catch (LogicException) {
            return null;
        }
    }
}
