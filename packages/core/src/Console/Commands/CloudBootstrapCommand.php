<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Install\BuildAndAnnounceInstallSpecAction;
use Capell\Core\Actions\Install\VerifyCloudSiteBuildCompatibilityEnvelopeAction;
use Capell\Core\Exceptions\OutboundRequestRefusedException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Auth\TemporaryAdminPassword;
use Capell\Core\Support\Http\OutboundHttp;
use Capell\Core\Support\Http\OutboundHttpPolicy;
use Capell\Core\Support\Install\ThemePackageCandidates;
use Capell\Core\Support\Json\JsonCodec;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Symfony\Component\Console\Command\Command as CommandAlias;
use Throwable;

class CloudBootstrapCommand extends Command
{
    private const string SIGNED_IN_WARNING = 'The admin has already signed in, so their password was kept. Send them a sign-in link with capell:admin-login-link if they cannot sign in.';

    protected $hidden = true;

    protected $signature = 'capell:cloud-bootstrap';

    protected $description = 'Bootstrap and register a Capell install running on Laravel Cloud.';

    public function handle(): int
    {
        if ($this->cloudConfigString('install_mode') !== 'cloud') {
            $this->components->info('Capell Cloud bootstrap skipped outside cloud install mode.');

            return CommandAlias::SUCCESS;
        }

        $registrationUrl = $this->requiredConfigurationValue('registration_url', 'CAPELL_CLOUD_REGISTRATION_URL');
        $registrationToken = $this->requiredConfigurationValue('registration_token', 'CAPELL_REGISTRATION_TOKEN');
        $appUrl = rtrim($this->cloudConfigString('site_url'), '/');

        if ($registrationUrl === '' || $registrationToken === '') {
            return CommandAlias::FAILURE;
        }

        $installed = $this->isInstalled();

        if ($appUrl === '') {
            if (! $installed) {
                $this->components->info('Capell Cloud site URL not assigned yet; install deferred until CAPELL_SITE_URL is set.');
            }

            return CommandAlias::SUCCESS;
        }

        $instanceId = $this->instanceId($appUrl);
        $pendingCredentials = false;

        try {
            if (! $installed) {
                $bootstrap = $this->fetchBootstrapCredentials($registrationUrl, $registrationToken, $instanceId, $appUrl);

                if (! is_array($bootstrap) || (string) ($bootstrap['password'] ?? '') === '') {
                    $this->components->error('Capell Cloud bootstrap credentials were not available.');

                    return CommandAlias::FAILURE;
                }

                resolve(VerifyCloudSiteBuildCompatibilityEnvelopeAction::class)->handle(
                    $registrationToken,
                    is_array($bootstrap['_site_build_compatibility'] ?? null) ? $bootstrap['_site_build_compatibility'] : null,
                    $this->cloudConfigString('install_packages'),
                );
                $this->installCapell($appUrl, $bootstrap);
                $this->markInstalledAdmin($bootstrap);
            } else {
                $bootstrap = $this->fetchBootstrapCredentials($registrationUrl, $registrationToken, $instanceId, $appUrl);

                if (is_array($bootstrap) && (string) ($bootstrap['password'] ?? '') !== '') {
                    $pendingCredentials = true;
                    $this->applyCredentialsToInstalledAdmin($bootstrap);
                }
            }

            $this->registerInstance($registrationUrl, $registrationToken, $instanceId, $appUrl);
        } catch (RequestException|ConnectionException $exception) {
            if ($installed && ! $pendingCredentials) {
                // An installed site with no credentials waiting needs nothing from Capell to serve. A redeploy
                // Capell did not start (a git push or a manual deploy) carries a registration token Capell has
                // since retired, so it is refused; failing here would fail a deploy that is otherwise healthy.
                Log::warning('Capell Cloud bootstrap could not reach Capell for an installed site; the deploy continues.', [
                    'status' => $exception instanceof RequestException ? $exception->response->status() : null,
                    'exception' => $exception::class,
                ]);
                $this->components->warn("Capell did not accept this installed site's registration, which is expected for a redeploy Capell did not start. The site is installed, so the deploy continues.");

                return CommandAlias::SUCCESS;
            }

            $this->components->error('Capell Cloud bootstrap failed while contacting Capell.');

            return CommandAlias::FAILURE;
        } catch (OutboundRequestRefusedException) {
            $this->components->error('Capell Cloud bootstrap did not contact Capell: CAPELL_CLOUD_REGISTRATION_URL must be an https address on a public host.');

            return CommandAlias::FAILURE;
        }

        $this->components->info('Capell Cloud bootstrap complete.');

        return CommandAlias::SUCCESS;
    }

    private function requiredConfigurationValue(string $key, string $environmentKey): string
    {
        $value = $this->cloudConfigString($key);

        if ($value === '') {
            $this->components->error(sprintf('%s is required for Capell Cloud bootstrap.', $environmentKey));
        }

        return $value;
    }

    private function cloudConfigString(string $key, string $default = ''): string
    {
        $value = config('capell.cloud.' . $key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * Flag the freshly installed admin for a password change when Capell generated their password.
     * A password the customer chose themselves stays as it is.
     *
     * @param  array<array-key, mixed>  $bootstrap
     */
    private function markInstalledAdmin(array $bootstrap): void
    {
        $admin = $this->bootstrapAdmin($bootstrap);

        if (! $admin instanceof Model) {
            return;
        }

        $temporary = $this->passwordIsTemporary($bootstrap);
        resolve(TemporaryAdminPassword::class)->setPassword($admin, (string) $bootstrap['password'], $temporary);

        if ($temporary) {
            $this->components->info('The admin must choose a new password when they first sign in.');
        }
    }

    /**
     * Apply credentials Capell supplied again to an install that already exists, for example after an
     * interrupted first deploy created the admin with a password nobody received. The password is only
     * replaced while the admin has never signed in, so a password someone uses is never overwritten.
     *
     * @param  array<array-key, mixed>  $bootstrap
     */
    private function applyCredentialsToInstalledAdmin(array $bootstrap): void
    {
        $admin = $this->bootstrapAdmin($bootstrap);

        if (! $admin instanceof Model) {
            $this->components->warn('Capell supplied admin credentials, but no user has that email address. Nothing was changed.');

            return;
        }

        $temporaryAdminPassword = resolve(TemporaryAdminPassword::class);

        if (! $temporaryAdminPassword->tracksSignIns($admin) || $temporaryAdminPassword->hasSignedIn($admin)) {
            $this->components->warn(self::SIGNED_IN_WARNING);

            return;
        }

        $temporary = $this->passwordIsTemporary($bootstrap);

        if (! $temporaryAdminPassword->setPasswordIfNeverSignedIn($admin, (string) $bootstrap['password'], $temporary)) {
            // The admin signed in after we read them; their password stands.
            $this->components->warn(self::SIGNED_IN_WARNING);

            return;
        }

        $this->components->info($temporary
            ? 'The admin password was replaced. The admin must choose a new password when they first sign in.'
            : 'The admin password was replaced.');
    }

    /** @param  array<array-key, mixed>  $bootstrap */
    private function passwordIsTemporary(array $bootstrap): bool
    {
        return filter_var($bootstrap['password_temporary'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param  array<array-key, mixed>  $bootstrap */
    private function bootstrapAdmin(array $bootstrap): ?Model
    {
        $email = (string) ($bootstrap['email'] ?? $this->cloudConfigString('admin_user.email'));
        $userModel = config('auth.providers.users.model');

        if ($email === '' || (string) ($bootstrap['password'] ?? '') === '' || ! is_string($userModel) || ! is_a($userModel, Model::class, true)) {
            return null;
        }

        $admin = $userModel::query()->where('email', $email)->first();

        return $admin instanceof Model ? $admin : null;
    }

    /** @return array<array-key, mixed>|null */
    private function fetchBootstrapCredentials(string $registrationUrl, string $registrationToken, string $instanceId, string $appUrl): ?array
    {
        $response = $this->registrationRequest($registrationUrl)
            ->post($registrationUrl, [
                'registration_token' => $registrationToken,
                'instance_id' => $instanceId,
                'webhook_url' => $this->webhookUrl($appUrl),
                'app_url' => $appUrl,
                'bootstrap_only' => true,
            ])
            ->throw();

        $bootstrap = $response->json('data.admin_bootstrap');

        if (is_array($bootstrap)) {
            $siteSpec = $response->json('data.site_spec');
            if (is_array($siteSpec)) {
                $bootstrap['_site_spec'] = $siteSpec;
            }

            $compatibility = $response->json('data.site_build_compatibility');
            $bootstrap['_site_build_compatibility'] = is_array($compatibility) ? $compatibility : null;
        }

        return is_array($bootstrap) ? $bootstrap : null;
    }

    /**
     * @param  array<array-key, mixed>  $bootstrap
     */
    private function installCapell(string $appUrl, array $bootstrap): void
    {
        $packages = $this->cloudConfigString('install_packages');

        $arguments = [
            '--url' => $appUrl,
            '--theme' => $this->cloudConfigString('install_theme', 'default'),
            '--no-interaction' => true,
        ];

        if ($packages !== '') {
            $arguments['--packages'] = $packages;
        }

        // The customer's account is the installer's configured administrator, so the install creates it
        // with the password Capell holds and prints no sign-in link into the deploy log.
        $admin = [
            'name' => (string) ($bootstrap['name'] ?? $this->cloudConfigString('admin_user.name', 'Admin')),
            'email' => (string) ($bootstrap['email'] ?? $this->cloudConfigString('admin_user.email')),
            'password' => (string) ($bootstrap['password'] ?? ''),
        ];
        $adminKeys = ['capell-installer.admin_user', 'capell.install.admin_user'];
        $previousAdmins = [];
        foreach ($adminKeys as $key) {
            $previousAdmins[$key] = config($key);
            config()->set($key, $admin);
        }

        try {
            $exitCode = $this->call('capell:install', $arguments);
        } finally {
            foreach ($previousAdmins as $key => $value) {
                config()->set($key, $value);
            }
        }

        throw_if($exitCode !== CommandAlias::SUCCESS, RuntimeException::class, 'Capell installer failed during cloud bootstrap.');

        $siteSpec = $bootstrap['_site_spec'] ?? null;
        if (! is_array($siteSpec)) {
            return;
        }

        $specPath = $this->createTemporarySiteSpec($siteSpec);

        try {
            BuildAndAnnounceInstallSpecAction::run($specPath, true);
        } finally {
            if (is_file($specPath)) {
                unlink($specPath);
            }
        }
    }

    /** @param array<string, mixed> $siteSpec */
    private function createTemporarySiteSpec(array $siteSpec): string
    {
        $contents = JsonCodec::encode($siteSpec, JSON_UNESCAPED_SLASHES);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'capell-site-spec-' . bin2hex(random_bytes(16));
            $handle = fopen($path, 'x+b');

            if ($handle === false) {
                continue;
            }

            try {
                throw_if(! chmod($path, 0600), RuntimeException::class, 'Unable to secure temporary Capell site spec.');
                $written = fwrite($handle, $contents);
                throw_if($written !== strlen($contents), RuntimeException::class, 'Unable to write temporary Capell site spec.');

                return $path;
            } catch (Throwable $throwable) {
                unlink($path);

                throw $throwable;
            } finally {
                fclose($handle);
            }
        }

        throw new RuntimeException('Unable to create temporary Capell site spec.');
    }

    private function registerInstance(string $registrationUrl, string $registrationToken, string $instanceId, string $appUrl): void
    {
        $response = $this->registrationRequest($registrationUrl)
            ->post($registrationUrl, [
                'registration_token' => $registrationToken,
                'instance_id' => $instanceId,
                'webhook_url' => $this->webhookUrl($appUrl),
                'app_url' => $appUrl,
                'capell_version' => CapellCore::getInstalledPrettyVersion('capell-app/core'),
                'health' => $this->health($appUrl),
            ])
            ->throw();

        // A redirect is not followed, so it must not count as a registration.
        throw_unless($response->successful(), RequestException::class, $response);
    }

    /**
     * The registration endpoint receives the registration token and answers with
     * the bootstrap administrator's credentials, so it is reached over https only,
     * on a public host and without following redirects.
     */
    private function registrationRequest(string $registrationUrl): PendingRequest
    {
        return OutboundHttp::guarded(OutboundHttpPolicy::configuredEndpoint($registrationUrl, 20))->acceptJson();
    }

    private function isInstalled(): bool
    {
        return Schema::hasTable((new Site)->getTable())
            && Site::query()->exists();
    }

    private function instanceId(string $appUrl): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, implode('|', [
            (string) config('app.key'),
            $appUrl,
        ]))->toString();
    }

    private function webhookUrl(string $appUrl): string
    {
        if (Route::has('capell.marketplace.webhook')) {
            return $appUrl . '/' . ltrim(route('capell.marketplace.webhook', absolute: false), '/');
        }

        return $appUrl . '/capell/marketplace/webhook';
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function health(string $appUrl): array
    {
        return [
            'installed' => $this->isInstalled(),
            'site_count' => Schema::hasTable((new Site)->getTable()) ? Site::query()->count() : 0,
            'app_url' => $appUrl,
            'capell_version' => CapellCore::getInstalledPrettyVersion('capell-app/core'),
            'marketplace_webhook_route' => Route::has('capell.marketplace.webhook'),
            'admin_route' => Route::has('filament.admin.pages.dashboard') || Route::has('filament.admin.auth.login'),
            'install_theme' => resolve(ThemePackageCandidates::class)->inputThemeKey($this->cloudConfigString('install_theme', 'default')) ?? 'default',
            'install_package_count' => count(array_filter(explode(',', $this->cloudConfigString('install_packages')))),
        ];
    }
}
