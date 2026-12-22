<?php

declare(strict_types=1);

namespace Capell\Admin\Tests;

use AmidEsfahani\FilamentTinyEditor\TinyeditorServiceProvider;
use BezhanSalleh\FilamentShield\FilamentShieldServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\AbstractTestCase;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use CodeWithDennis\FilamentSelectTree\FilamentSelectTreeServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Pages\Page;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Guava\IconPicker\IconPickerServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use LaraZeus\SpatieTranslatable\SpatieTranslatableServiceProvider;
use Livewire\LivewireServiceProvider;
use Override;
use Pboivin\FilamentPeek\FilamentPeekServiceProvider;
use ReflectionProperty;
use Saade\FilamentAdjacencyList\FilamentAdjacencyListServiceProvider;
use STS\FilamentImpersonate\FilamentImpersonateServiceProvider;
use Tanmuhittin\LaravelGoogleTranslate\LaravelGoogleTranslateServiceProvider;

class AdminTestCase extends AbstractTestCase
{
    use CreatesAdminUser;

    protected function setUp(): void
    {
        // Registering a plain extension page switches off the menu flag that every page inherits from Filament, and a
        // static value outlives the test. Before boot, so what the app registers itself still counts.
        new ReflectionProperty(Page::class, 'shouldRegisterNavigation')->setValue(null, true);

        parent::setUp();

        // Dashboard tests expect the dashboard; the guided setup redirect has its own tests.
        config()->set('capell-admin.dashboard.guided_setup.redirect', false);

        $this->withoutVite();

        $this->registerAndMigrateSettings(
            CapellCore::getSettingMigrations(),
            __DIR__ . '/../../../packages/core/database/settings',
        );

        $this->registerAndMigrateSettings(
            CapellAdmin::getSettingMigrations(),
            __DIR__ . '/../../../packages/admin/database/settings',
        );
    }

    /**
     * @return list<class-string>
     */
    public static function adminPackageProviders(): array
    {
        return [
            ActionsServiceProvider::class,
            SpatieTranslatableServiceProvider::class,
            TinyeditorServiceProvider::class,
            FilamentServiceProvider::class,
            FilamentAdjacencyListServiceProvider::class,
            FilamentShieldServiceProvider::class,
            FilamentSelectTreeServiceProvider::class,
            FilamentPeekServiceProvider::class,
            FilamentImpersonateServiceProvider::class,
            FormsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            IconPickerServiceProvider::class,
            LaravelGoogleTranslateServiceProvider::class,
            SupportServiceProvider::class,
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            NotificationsServiceProvider::class,
            AdminServiceProvider::class,
            AdminPanelProvider::class,
            LivewireServiceProvider::class,
        ];
    }

    #[Override]
    protected function shouldResetTestbenchMigrationState(): bool
    {
        return false;
    }

    protected function getPackageServiceName(): string
    {
        return 'capell-admin';
    }

    /** @return array<int, string> */
    #[Override]
    protected function resolveMigrationPaths(): array
    {
        return [
            ...parent::resolveMigrationPaths(),
            ...array_map(
                static fn (string $migration): string => __DIR__ . '/../database/migrations/' . $migration . '.php',
                CapellAdmin::getMigrations(),
            ),
        ];
    }

    /**
     * @return list<class-string>
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values([
            ...parent::getDefaultPackageProviders(),
            ...self::adminPackageProviders(),
        ]);
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        Config::set('capell-admin.upgrades.notifications.enabled', true);
        Config::set('capell-admin.upgrades.notifications.frequency', 'weekly');

        // Shield's super_admin Gate::before bypass is normally registered by FilamentShieldPlugin.
        // Since AdminPanelProvider does not include that plugin, we register the bypass here so
        // permission checks in policies never throw PermissionDoesNotExist for super_admin users.
        // A test of real permission records sets testing.super_admin_gate_bypass to false, as an app without the plugin runs.
        Gate::before(
            fn (mixed $user, string $ability): ?bool => config('testing.super_admin_gate_bypass', true) !== false && $user?->hasRole('super_admin') ? true : null,
        );
    }

    /** @param array<int, string>|null $packages */
    #[Override]
    protected function registerPackageConfigs(Application $app, ?array $packages = null): void
    {
        parent::registerPackageConfigs($app, $packages);

        $this->registerPublishConfig('admin');
    }
}
