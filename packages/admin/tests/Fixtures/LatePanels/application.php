<?php

declare(strict_types=1);

// The bootstrap/app.php of a small site with Capell and a panel of its own, for commands in a process of their own.
// In a test's own process the panels are made at the start, as they are for a request.

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\Panels\LatePanels;
use Capell\Admin\Tests\Fixtures\LatePanels\DrawPageJob;
use Capell\Admin\Tests\Fixtures\LatePanels\OwnAdminPanelProvider;
use Capell\Admin\Tests\Fixtures\LatePanels\StaffPanelProvider;
use Capell\Admin\Tests\Fixtures\LatePanels\WriteAdminLinkJob;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Console\StoredCommandList;
use Capell\Core\Support\Migration\MigrationRootRegistry;
use Capell\Tests\Fixtures\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

return static function (string $site): Application {
    /** @var array{providers: list<class-string>, packages: list<string>} $named */
    $named = json_decode((string) file_get_contents($site . '/site.json'), true, flags: JSON_THROW_ON_ERROR);

    $app = Application::configure($site)
        ->withRouting(web: $site . '/routes/web.php', health: '/up')
        ->withMiddleware()
        ->withExceptions()
        ->withProviders([...$named['providers'], is_file($site . '/own-panel') ? OwnAdminPanelProvider::class : AdminPanelProvider::class, StaffPanelProvider::class], withBootstrapProviders: false)
        ->create();

    // The providers are named above; the checkout's own list would add its development tools.
    $app->instance(PackageManifest::class, new class(new Filesystem, $site, $site . '/bootstrap/cache/packages.php') extends PackageManifest
    {
        /** @return array<string, mixed> */
        protected function getManifest(): array
        {
            return [];
        }
    });
    $app->booting(static function () use ($named): void {
        // A site has people who sign in. Shield 4.4 asks their model for its guards when it starts a panel.
        config()->set('auth.providers.users.model', User::class);
        foreach ($named['packages'] as $package) {
            CapellCore::forcePackageInstalled($package);
        }
    });

    $app->booted(static function (): void {
        Artisan::command('site:light', function (): void {
            /** @var Command $this */
            $this->line(json_encode([
                'waiting' => resolve(LatePanels::class)->isWaiting(),
                'megabytes' => round(memory_get_peak_usage() / 1024 / 1024, 1),
                'files' => count(get_included_files()),
            ], JSON_THROW_ON_ERROR));
        });
        Artisan::command('site:store-commands', function (): void {
            resolve(StoredCommandList::class)->store();
        });
        Artisan::command('site:form', function (): void {
            /** @var Command $this */
            $this->line(json_encode([
                'waiting' => resolve(LatePanels::class)->isWaiting(),
                'macros' => TextInput::make('title')->helperCountText() instanceof TextInput,
            ], JSON_THROW_ON_ERROR));
        });
        // What the application adds itself, after the packages: the same name as a macro of Capell.
        TextInput::macro('uppercase', fn (): string => 'own');
        Artisan::command('site:query', function (): void {
            /** @var Command $this */
            $this->line(json_encode([
                'sql' => DB::table('pages')->whereNullOr('name', '=', 'x')->toSql(),
                'own' => TextInput::make('title')->uppercase(),
            ], JSON_THROW_ON_ERROR));
        });
        Artisan::command('site:link', function (): void {
            /** @var Command $this */
            $home = route('home');
            $waiting = resolve(LatePanels::class)->isWaiting();
            $this->line(json_encode([
                'home' => $home,
                'waiting' => $waiting,
                'staff' => route('filament.staff.pages.dashboard'),
            ], JSON_THROW_ON_ERROR));
        });
        Artisan::command('site:mail', function (): void {
            /** @var Command $this */
            app()->setLocale('nl');
            Mail::raw('Read it: ' . PageResource::getUrl('edit', ['record' => 7]), static function (Message $message): void {
                $message->to('editor@example.test')->subject('A page waits for you');
            });
            $this->line(json_encode([
                'mail' => (string) file_get_contents(storage_path('logs/laravel.log')),
                'staff' => route('filament.staff.pages.dashboard'),
                'staffHelp' => route('filament.staff.help'),
                'locale' => app()->getLocale(),
                'default' => Filament::getDefaultPanel()->getId(),
            ], JSON_THROW_ON_ERROR));
        });
        Artisan::command('site:pages', function (): void {
            $root = dirname(__DIR__, 5);
            $fixtures = $root . '/tests/database/migrations';
            resolve(MigrationRootRegistry::class)->register('capell-tests/vendor-fixtures', $fixtures, [
                '2025_07_20_161855_create_media_table' => 'media',
                '2025_07_20_161852_create_permission_tables' => ['permissions', 'roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions'],
                '2025_08_02_100000_create_activity_log_table' => 'activity_log',
                '2025_11_20_000000_create_settings_table' => 'settings',
            ]);
            Artisan::call('migrate:fresh', ['--realpath' => true, '--force' => true, '--path' => [
                $root . '/vendor/orchestra/testbench-core/laravel/migrations',
                $fixtures,
                ...array_map(static fn (string $name): string => $root . '/packages/core/database/migrations/' . $name . '.php', CapellCore::getMigrations()),
                ...array_map(static fn (string $name): string => $root . '/packages/admin/database/migrations/' . $name . '.php', CapellAdmin::getMigrations()),
                ...array_map(static fn (string $package): string => $root . '/packages/' . $package . '/database/settings', ['core', 'admin', 'frontend', 'marketplace']),
            ]]);
            $site = Site::factory()->withTranslations(siteDomainData: ['domain' => 'site.example.test', 'scheme' => 'https', 'path' => null, 'default' => true])->create();
            Page::factory()->site($site)->home()->withTranslations(slug: '/')->create(['meta' => null]);
            Page::factory()->site($site)->withTranslations(slug: 'about')->create(['meta' => null]);
        });
        Artisan::command('site:queue-pages', function (): void {
            dispatch(new DrawPageJob('https://site.example.test/about'));
            dispatch(new DrawPageJob('https://site.example.test/'));
            dispatch(new DrawPageJob('https://site.example.test/admin/unclaimed'));
            dispatch(new DrawPageJob('https://staff.example.test/staff/login'));
        });
        Artisan::command('site:queue', function (): void {
            Schema::create('jobs', static function (Blueprint $table): void {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
            dispatch(new WriteAdminLinkJob(asks: false));
            dispatch(new WriteAdminLinkJob(asks: true));
            dispatch(new WriteAdminLinkJob(asks: true));
        });
    });

    return $app;
};
