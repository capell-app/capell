<?php

declare(strict_types=1);

use Capell\Core\Actions\Assets\PlaceFinishedStylesAction;
use Capell\Core\Actions\RunNpmBuildAction;
use Capell\Core\Support\Assets\FinishedStylesheetRegistry;
use Capell\Core\Support\Install\FilamentThemeViteConfig;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

const FINISHED_PUBLIC_ENTRY = 'resources/css/capell/frontend.css';

beforeEach(function (): void {
    $this->source = storage_path('framework/testing/finished-styles');
    File::ensureDirectoryExists($this->source . '/public');
    app()->usePublicPath($this->source . '/public');
    File::put($this->source . '/frontend.css', '.page{color:red}');
    File::put($this->source . '/admin.css', '.panel{color:red}');
    $this->registry = new FinishedStylesheetRegistry;
    $this->registry->register(FINISHED_PUBLIC_ENTRY, $this->source . '/frontend.css');
    $this->registry->register(FilamentThemeViteConfig::THEME_PATH, $this->source . '/admin.css');

    app()->instance(FinishedStylesheetRegistry::class, $this->registry);
});

afterEach(function (): void {
    File::deleteDirectory($this->source);
    File::delete(base_path(FilamentThemeViteConfig::CONFIG_PATH));
});

function finishedStyle(string $entry, string $directory = 'build'): string
{
    $manifest = json_decode(File::get(public_path($directory . '/manifest.json')), true, flags: JSON_THROW_ON_ERROR);

    return File::get(public_path($directory . '/' . $manifest[$entry]['file']));
}

it('serves the finished styles, and every entry a page can link, through the Vite manifest', function (): void {
    expect(PlaceFinishedStylesAction::run())->toBeTrue()
        ->and(finishedStyle(FINISHED_PUBLIC_ENTRY))->toBe('.page{color:red}')
        ->and(finishedStyle(FilamentThemeViteConfig::THEME_PATH))->toBe('.panel{color:red}')
        ->and((string) resolve(Vite::class)([FINISHED_PUBLIC_ENTRY, 'resources/css/app.css', 'resources/js/app.js']))
        ->toContain('/build/assets/frontend-', '/build/assets/app-');
});

it('never touches a build of the site itself', function (bool $onlyRefresh): void {
    File::ensureDirectoryExists(public_path('build/assets'));
    File::put(public_path('build/manifest.json'), '{"own":{"file":"assets/own.css"}}');
    File::put(public_path('build/assets/own.css'), '.own{}');

    expect(PlaceFinishedStylesAction::run(onlyRefresh: $onlyRefresh))->toBeFalse()
        ->and(File::get(public_path('build/manifest.json')))->toBe('{"own":{"file":"assets/own.css"}}')
        ->and(File::files(public_path('build/assets')))->toHaveCount(1);
})->with(['install' => false, 'update' => true]);

it('does not start using the finished styles on a site that builds its own', function (): void {
    // Bug caught: a deploy into a new release directory that does not find npm went live without the site's own styles.
    $lockfile = base_path('package-lock.json');
    File::put($lockfile, '{}');

    try {
        expect(PlaceFinishedStylesAction::run())->toBeFalse()
            ->and(File::exists(public_path('build/manifest.json')))->toBeFalse();
    } finally {
        File::delete($lockfile);
    }
});

it('leaves a build the site made over the finished styles, even when the note is still there', function (): void {
    PlaceFinishedStylesAction::run();
    File::put(public_path('build/manifest.json'), '{"own":{"file":"assets/own.css"}}');

    expect(PlaceFinishedStylesAction::run())->toBeFalse()
        ->and(File::get(public_path('build/manifest.json')))->toBe('{"own":{"file":"assets/own.css"}}');
});

it('brings the styles of a new release on an update, and keeps one older set for stored pages', function (): void {
    expect(PlaceFinishedStylesAction::run(onlyRefresh: true))->toBeFalse()
        ->and(File::exists(public_path('build/manifest.json')))->toBeFalse();

    PlaceFinishedStylesAction::run();

    foreach (['.page{color:green}', '.page{color:blue}'] as $css) {
        File::put($this->source . '/frontend.css', $css);
        expect(PlaceFinishedStylesAction::run(onlyRefresh: true))->toBeTrue()
            ->and(finishedStyle(FINISHED_PUBLIC_ENTRY))->toBe($css);
    }

    // Placing the same release twice must not age the set before it.
    PlaceFinishedStylesAction::run();
    $kept = array_map(File::get(...), File::glob(public_path('build/assets/frontend-*.css')));
    sort($kept);

    expect($kept)->toBe(['.page{color:blue}', '.page{color:green}']);
});

it('puts the panel styles where an application with its own panel build reads them', function (): void {
    File::put(base_path(FilamentThemeViteConfig::CONFIG_PATH), "export default { plugins: [laravel({ input: ['resources/css/filament/admin/theme.css'], buildDirectory: 'build/filament' })] }");

    PlaceFinishedStylesAction::run();

    expect(finishedStyle(FilamentThemeViteConfig::THEME_PATH, 'build/filament'))->toBe('.panel{color:red}');
});

it('uses the fuller file when two packages bring one for the same entry', function (): void {
    File::put($this->source . '/fuller.css', '.fuller{}');
    $this->registry->register(FINISHED_PUBLIC_ENTRY, $this->source . '/fuller.css', priority: 10);
    $this->registry->register(FINISHED_PUBLIC_ENTRY, $this->source . '/frontend.css');

    PlaceFinishedStylesAction::run();

    expect(finishedStyle(FINISHED_PUBLIC_ENTRY))->toBe('.fuller{}');
});

it('refuses an entry outside resources', function (string $entry): void {
    expect(fn () => $this->registry->register($entry, $this->source . '/frontend.css'))->toThrow(InvalidArgumentException::class);
})->with(['../resources/css/a.css', 'resources/../a.css', 'public/a.css', 'resources/js/a.js']);

it('does nothing when no package brings finished styles', function (): void {
    app()->instance(FinishedStylesheetRegistry::class, new FinishedStylesheetRegistry);

    expect(PlaceFinishedStylesAction::run())->toBeFalse()
        ->and(File::exists(public_path('build')))->toBeFalse();
});

it('rebuilds the assets of a site without npm from the finished styles', function (): void {
    Process::fake();
    $path = getenv('PATH');
    putenv('PATH=' . $this->source);

    try {
        RunNpmBuildAction::run();
    } finally {
        putenv('PATH=' . $path);
    }

    Process::assertNothingRan();
    expect(finishedStyle(FINISHED_PUBLIC_ENTRY))->toBe('.page{color:red}');
});
