<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands\Concerns;

use Capell\Core\Actions\Install\DetectInitialInstallationAction;
use Capell\Core\Actions\Install\EnsureDatabaseExistsAction;
use Capell\Core\Actions\Install\FindTableCollisionsAction;
use Capell\Core\Data\Install\PanelProviderData;
use Capell\Core\Data\Install\TableCollisionData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\PanelProviderTargetResolver;
use Capell\Core\Support\Install\Patches\EmbeddedPanelPluginPatch;
use Capell\Core\Support\Packages\PackageInstallRoot;
use Capell\Core\Support\Patching\EnvFileEditor;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Core\Support\UserKeyType;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Command\Command as CommandAlias;
use Throwable;

/**
 * `capell:install --panel=<id>`: installs Capell into a Filament panel the host already runs. The host keeps
 * its User model, roles and permission tables, accounts, theme, home page and front-end build. The only host
 * files changed are the named panel provider (one plugin line and its import) and .env (CAPELL_PANEL_MODE and
 * CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY).
 */
trait InstallsIntoEmbeddedPanel
{
    /** Packages every embedded install sets up. Extensions are added from Admin afterwards. */
    private const array EMBEDDED_PACKAGES = ['capell-app/core', 'capell-app/admin'];

    /** Part of capell-app/capell: set up as well when Composer brought them, as they run from then on. */
    private const array EMBEDDED_PACKAGES_WHEN_PRESENT = ['capell-app/frontend', 'capell-app/marketplace'];

    /** The plan names these under "Not changed": they are the host's. */
    private const array HOST_PERMISSION_TABLES = ['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'];

    /** Options that choose content, extensions or a theme, which an embedded install leaves to Admin. */
    private const array EMBEDDED_REFUSED_OPTIONS = ['site-type', 'packages', 'theme', 'demo'];

    /** Whether Admin keeps the host's own Users and Roles screens closed while the host has no policy for them. */
    private const string ACCOUNTS_ENV_KEY = 'CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY';

    private const string ACCOUNTS_CONFIG_KEY = 'capell-admin.embedded.refuse_accounts_without_policy';

    private function runEmbeddedInstall(): int
    {
        $selection = trim((string) $this->option('panel'));

        if ((bool) $this->option('force')) {
            return $this->refuseEmbeddedInstall(__('capell-core::install.embedded.force_refused'));
        }

        foreach (self::EMBEDDED_REFUSED_OPTIONS as $option) {
            $value = $this->option($option);
            if (! in_array($value, [null, false, ''], true)) {
                return $this->refuseEmbeddedInstall(__('capell-core::install.embedded.option_refused', ['option' => '--' . $option]));
            }
        }

        $resolver = resolve(PanelProviderTargetResolver::class);
        $providerPath = $resolver->resolve($selection)[0] ?? null;
        if ($providerPath === null) {
            $panels = $resolver->candidates()->map(fn (PanelProviderData $panel): string => $panel->panelId)->implode(', ');

            return $this->refuseEmbeddedInstall(__('capell-core::install.embedded.panel_unknown', [
                'panel' => $selection,
                'panels' => $panels !== '' ? $panels : '-',
            ]));
        }

        $match = $resolver->candidates()->first(fn (PanelProviderData $panel): bool => $panel->path === $providerPath);
        $panelId = $match instanceof PanelProviderData ? $match->panelId : $selection;

        if (! UserKeyType::isWholeNumber()) {
            return $this->refuseEmbeddedInstall((string) __('capell-core::install.user_key.not_a_number'));
        }

        $email = $this->option('admin-email');

        if ($this->option('plan')) {
            $this->outputEmbeddedPlan($providerPath, $panelId, is_string($email) && trim((string) $email) !== '' ? trim((string) $email) : null);

            return CommandAlias::SUCCESS;
        }

        if (! is_string($email) || trim((string) $email) === '') {
            return $this->refuseEmbeddedInstall(__('capell-core::install.embedded.admin_email_required'));
        }

        $user = $this->existingEmbeddedAdministrator(trim((string) $email));
        if (! $user instanceof Authenticatable) {
            return $this->refuseEmbeddedInstall(__('capell-core::install.embedded.admin_email_unknown', ['email' => trim((string) $email)]));
        }

        $patch = new EmbeddedPanelPluginPatch($providerPath);

        // A second run changes nothing; a standalone install is never converted.
        if ($this->holdsExistingSite()) {
            if (InstallMode::isEmbedded() && $patch->probe() === PatchStatus::AlreadyApplied) {
                $this->info((string) __('capell-core::install.embedded.already_installed', ['panel' => $panelId]));

                return CommandAlias::SUCCESS;
            }

            return $this->refuseEmbeddedInstall(__('capell-core::install.embedded.standalone_installed', ['panel' => $panelId]));
        }

        $status = $patch->probe();
        if ($status !== PatchStatus::Applicable && $status !== PatchStatus::AlreadyApplied) {
            return $this->refuseEmbeddedInstall((string) $patch->reason());
        }

        $collisions = FindTableCollisionsAction::run($this->embeddedPackages());
        if ($collisions !== []) {
            return $this->refuseEmbeddedInstall(__('capell-core::install.tables.choice_required', [
                'tables' => implode(', ', array_map(static fn (TableCollisionData $collision): string => $collision->table, $collisions)),
            ]));
        }

        // Before the panel provider gets the plugin line: CapellAdminPlugin::make()->embedded() refuses to boot without it.
        if (! $this->useEmbeddedMode()) {
            return CommandAlias::FAILURE;
        }

        // This process booted without the plugin line, so it cannot find the panel from it as later ones do.
        config(['capell-admin.panel.id' => $panelId]);

        $this->line((string) __('capell-core::install.embedded.intro', [
            'panel' => $panelId,
            'path' => str_replace(base_path() . DIRECTORY_SEPARATOR, '', $providerPath),
        ]));

        $reporter = $this->installReporter();
        EnsureDatabaseExistsAction::run($reporter);

        $result = $this->runInstallOrchestration(
            inputData: $this->embeddedInstallInput($providerPath, $user),
            reporter: $reporter,
            runNpmBuild: false,
            cachesToClear: [],
        );

        if ($result === CommandAlias::SUCCESS) {
            $this->info((string) __('capell-core::install.embedded.complete', ['panel' => $panelId, 'email' => trim((string) $email)]));
            $this->line((string) (config(self::ACCOUNTS_CONFIG_KEY) === false
                ? __('capell-core::install.embedded.accounts_open')
                : __('capell-core::install.embedded.accounts_closed')));
            $this->outputPanelThemeSources();
        }

        return $result;
    }

    /**
     * The host's own theme is built without Capell's views until it names them. The folder depends on whether
     * Composer brought capell-app/capell or the packages one by one, so the lines are printed ready to copy.
     */
    private function outputPanelThemeSources(): void
    {
        $this->newLine();
        $this->line((string) __('capell-core::install.embedded.theme_sources'));

        foreach (array_intersect(['capell-app/admin', 'capell-app/marketplace'], $this->embeddedPackages()) as $package) {
            $this->line(sprintf(
                "@source '../../../../%s/**/*.blade.php';",
                PackageInstallRoot::relativeToApplication($package, 'resources/views'),
            ));
        }

        $this->line("@source '../../../../storage/capell/tailwind-classes.txt';");
    }

    /** @return list<string> */
    private function embeddedPackages(): array
    {
        return [
            ...self::EMBEDDED_PACKAGES,
            ...array_values(array_filter(self::EMBEDDED_PACKAGES_WHEN_PRESENT, CapellCore::isPackageAvailable(...))),
        ];
    }

    private function refuseEmbeddedInstall(string $message): int
    {
        $this->failureExplained = true;
        $this->error($message);

        return CommandAlias::FAILURE;
    }

    private function existingEmbeddedAdministrator(string $email): ?Authenticatable
    {
        try {
            /** @var class-string<Model> $userModel */
            $userModel = config('auth.providers.users.model');

            if (! Schema::hasTable(new $userModel()->getTable())) {
                return null;
            }

            $user = $userModel::query()->where('email', $email)->first();

            return $user instanceof Authenticatable ? $user : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The mode is read at boot, by migrations and by every artisan process the install starts, so it is written
     * to .env and set for this process. Without a .env, the environment must already say embedded, and a cached
     * config file would hide the new value from the child processes.
     */
    private function useEmbeddedMode(): bool
    {
        // Child artisan processes (admin setup, the doctor) read a cached config file, not .env.
        if (is_file(app()->getCachedConfigPath())) {
            $this->refuseEmbeddedInstall(__('capell-core::install.embedded.config_cached'));

            return false;
        }

        $envPath = app()->environmentFilePath();

        if (is_file($envPath)) {
            $editor = new EnvFileEditor($envPath);
            if ($editor->get('CAPELL_PANEL_MODE') !== InstallMode::Embedded->value) {
                $editor->set('CAPELL_PANEL_MODE', InstallMode::Embedded->value)->save();
                $this->line((string) __('capell-core::install.embedded.mode_set'));
            }

            // Only a new install gets here. One without this line was installed by a release that kept the
            // host's own Users and Roles screens closed, and Admin goes on doing so.
            if ($editor->get(self::ACCOUNTS_ENV_KEY) === null) {
                $editor->set(self::ACCOUNTS_ENV_KEY, 'false')->save();
                config([self::ACCOUNTS_CONFIG_KEY => false]);
            }
        } elseif (Env::get('CAPELL_PANEL_MODE') !== InstallMode::Embedded->value) {
            $this->refuseEmbeddedInstall(__('capell-core::install.embedded.mode_env_missing'));

            return false;
        }

        // Child processes read the mode from .env or the environment; this process needs it now.
        config(['capell.install.mode' => InstallMode::Embedded->value]);

        return true;
    }

    private function embeddedInstallInput(string $providerPath, Authenticatable $user): InstallInputData
    {
        $siteUrl = $this->option('url');

        return new InstallInputData(
            siteUrl: is_string($siteUrl) && trim((string) $siteUrl) !== '' ? trim((string) $siteUrl) : $this->defaultSiteUrl(),
            packages: $this->embeddedPackages(),
            languages: $this->resolveLanguages(),
            demoContent: false,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
            userId: (int) $user->getAuthIdentifier(),
            seedDefaultData: true,
            integrateAdminPanel: false,
            adminPanel: $providerPath,
            initialInstallation: DetectInitialInstallationAction::run(),
            siteName: $this->resolveEmbeddedSiteName(),
        );
    }

    private function resolveEmbeddedSiteName(): ?string
    {
        $siteName = $this->option('site-name');

        return is_string($siteName) && trim((string) $siteName) !== '' ? trim((string) $siteName) : null;
    }

    /** A plain list for --plan: the files it writes, the tables it creates and the host tables it changes. */
    private function outputEmbeddedPlan(string $providerPath, string $panelId, ?string $email): void
    {
        $planned = array_filter(
            resolve(FindTableCollisionsAction::class)->planned($this->embeddedPackages()),
            static fn (TableCollisionData $table): bool => ! in_array($table->name, self::HOST_PERMISSION_TABLES, true),
        );
        $tables = array_values(array_unique(array_map(static fn (TableCollisionData $table): string => $table->table, $planned)));
        sort($tables);

        $this->line((string) __('capell-core::install.embedded.plan.title', ['panel' => $panelId]));
        $this->newLine();
        $this->line((string) __('capell-core::install.embedded.plan.files'));
        $files = [
            __('capell-core::install.embedded.plan.provider', ['path' => str_replace(base_path() . DIRECTORY_SEPARATOR, '', $providerPath)]),
            __('capell-core::install.embedded.plan.env'),
            __('capell-core::install.embedded.plan.accounts_env'),
            __('capell-core::install.embedded.plan.migrations'),
            __('capell-core::install.embedded.plan.storage_link'),
        ];
        if (in_array('capell-app/frontend', $this->embeddedPackages(), true)) {
            $files[] = __('capell-core::install.embedded.plan.frontend_files');
        }

        foreach ($files as $line) {
            $this->line('- ' . $line);
        }

        $this->newLine();
        $this->line((string) __('capell-core::install.embedded.plan.tables_created'));
        foreach ($tables as $table) {
            $this->line('- ' . $table);
        }

        $this->newLine();
        $this->line((string) __('capell-core::install.embedded.plan.host_tables'));
        $hostTables = [
            __('capell-core::install.embedded.plan.users'),
            __('capell-core::install.embedded.plan.media'),
            __('capell-core::install.embedded.plan.activity_log'),
            __('capell-core::install.embedded.plan.sessions_notifications'),
        ];
        foreach ($hostTables as $line) {
            $this->line('- ' . $line);
        }

        $this->newLine();
        $this->line(__('capell-core::install.embedded.plan.unchanged') . ': ' . __('capell-core::install.embedded.plan.unchanged_list'));
        $this->line((string) __('capell-core::install.embedded.accounts_open'));
        if ($email !== null) {
            $this->line((string) __('capell-core::install.embedded.plan.account', ['email' => $email]));
        }
    }
}
