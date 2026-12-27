<?php

declare(strict_types=1);

// The bootstrap/app.php of a small site with Capell and a panel of its own, for commands in a process of their own.
// In a test's own process the panels are made at the start, as they are for a request.

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\Panels\LatePanels;
use Capell\Admin\Tests\Fixtures\LatePanels\OwnAdminPanelProvider;
use Capell\Admin\Tests\Fixtures\LatePanels\StaffPanelProvider;
use Capell\Admin\Tests\Fixtures\LatePanels\WriteAdminLinkJob;
use Capell\Core\Facades\CapellCore;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Artisan;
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
