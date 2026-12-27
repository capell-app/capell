<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Deployment\ReleaseRootWriteGuard;
use Capell\Core\Support\Hosting\MultiNodeTopologyGuard;
use Capell\Core\Support\Security\LockdownStaticCacheSwitcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    config()->set('capell.multi_node', false);
    config()->set('capell.release_root_mode', 'mutable');
    config()->set('filesystems.disks.page_cache.root', storage_path('framework/testing/page-cache'));
    File::deleteDirectory(config('filesystems.disks.page_cache.root'));

    $preservedCachePaths = glob(storage_path('framework/testing/page-cache.capell-live-*'));

    foreach (is_array($preservedCachePaths) ? $preservedCachePaths : [] as $path) {
        File::deleteDirectory($path);
    }
});

afterEach(function (): void {
    File::deleteDirectory(config('filesystems.disks.page_cache.root'));

    $preservedCachePaths = glob(storage_path('framework/testing/page-cache.capell-live-*'));

    foreach (is_array($preservedCachePaths) ? $preservedCachePaths : [] as $path) {
        File::deleteDirectory($path);
    }
});

it('sets the live page cache aside and mirrors lockdown html into cached paths', function (): void {
    $root = config('filesystems.disks.page_cache.root');
    File::ensureDirectoryExists($root . '/about');
    File::put($root . '/index.html', '<h1>Live home</h1>');
    File::put($root . '/about/index.html', '<h1>Live about</h1>');

    $switcher = new LockdownStaticCacheSwitcher(
        new Filesystem,
        new MultiNodeTopologyGuard,
        new ReleaseRootWriteGuard,
    );
    $state = $switcher->activate();

    expect(File::get($root . '/index.html'))->toContain('Service unavailable')
        ->and(File::get($root . '/about/index.html'))->toContain('Service unavailable')
        ->and($state['preserved_root'])->toBeString()
        ->and(File::get($state['preserved_root'] . '/about/index.html'))->toBe('<h1>Live about</h1>');

});

it('lets stored pages follow changes made during a lockdown', function (): void {
    $root = config('filesystems.disks.page_cache.root');
    $copies = ['index.html', 'http.localhost/plan-your-visit.html', '~port-8200/http.localhost/feed.xml', '~port-8200/http.localhost/plan-your-visit.fragments.json'];

    foreach ([...$copies, '.gitignore', 'http.localhost/owner-notes.pdf'] as $path) {
        File::ensureDirectoryExists(dirname($root . '/' . $path));
        File::put($root . '/' . $path, 'old words');
    }

    $switcher = new LockdownStaticCacheSwitcher(new Filesystem, new MultiNodeTopologyGuard, new ReleaseRootWriteGuard);
    $state = $switcher->activate();
    $switcher->deactivate(['static_cache' => $state]);

    foreach ($copies as $path) {
        expect(File::exists($root . '/' . $path))->toBeFalse($path);
    }

    // What is no copy of a page is not ours to throw away.
    expect(File::get($root . '/.gitignore'))->toBe('old words')
        ->and(File::get($root . '/http.localhost/owner-notes.pdf'))->toBe('old words')
        ->and(File::exists($root . '/.capell-lockdown-cache.json'))->toBeFalse()
        ->and(File::exists($state['preserved_root']))->toBeFalse();
});

it('keeps stored error and maintenance pages, each as it was last written', function (): void {
    $root = config('filesystems.disks.page_cache.root');

    foreach (['error/http.localhost/404.html', 'error/http.localhost/500.html', 'error/http.retired/404.html', 'maintenance/http.localhost/index.html'] as $path) {
        File::ensureDirectoryExists(dirname($root . '/' . $path));
        File::put($root . '/' . $path, 'old words');
    }

    $switcher = new LockdownStaticCacheSwitcher(new Filesystem, new MultiNodeTopologyGuard, new ReleaseRootWriteGuard);
    $state = $switcher->activate();

    File::put($root . '/error/http.localhost/404.html', 'new words');
    File::ensureDirectoryExists($root . '/error/http.added');
    File::put($root . '/error/http.added/404.html', 'words of a new site');
    File::deleteDirectory($root . '/error/http.retired');
    $switcher->deactivate(['static_cache' => $state]);

    expect(File::get($root . '/error/http.localhost/404.html'))->toBe('new words')
        ->and(File::get($root . '/error/http.localhost/500.html'))->toBe('old words')
        ->and(File::get($root . '/error/http.added/404.html'))->toBe('words of a new site')
        ->and(File::exists($root . '/error/http.retired/404.html'))->toBeFalse()
        ->and(File::get($root . '/maintenance/http.localhost/index.html'))->toBe('old words');
});

it('lets stored pages follow changes when the folder was removed during a lockdown', function (): void {
    $root = config('filesystems.disks.page_cache.root');

    foreach (['http.localhost/plan-your-visit.html', 'error/http.localhost/404.html'] as $path) {
        File::ensureDirectoryExists(dirname($root . '/' . $path));
        File::put($root . '/' . $path, 'old words');
    }

    $switcher = new LockdownStaticCacheSwitcher(new Filesystem, new MultiNodeTopologyGuard, new ReleaseRootWriteGuard);
    $state = $switcher->activate();
    File::deleteDirectory($root);
    $switcher->deactivate(['static_cache' => $state]);

    expect(File::exists($root . '/http.localhost/plan-your-visit.html'))->toBeFalse()
        ->and(File::exists($root . '/error/http.localhost/404.html'))->toBeFalse();
});

it('gives error pages their own words again when the folder was cleared during a lockdown', function (): void {
    $root = config('filesystems.disks.page_cache.root');

    foreach (['http.localhost/plan-your-visit.html', 'error/http.localhost/404.html', 'error/http.localhost/500.html'] as $path) {
        File::ensureDirectoryExists(dirname($root . '/' . $path));
        File::put($root . '/' . $path, 'not found here');
    }

    $switcher = new LockdownStaticCacheSwitcher(new Filesystem, new MultiNodeTopologyGuard, new ReleaseRootWriteGuard);
    $state = $switcher->activate();
    // As the HTML Cache package clears it: all but the error and maintenance pages.
    File::deleteDirectory($root . '/http.localhost');
    File::delete([$root . '/index.html', $root . '/.capell-lockdown-cache.json']);
    File::put($root . '/error/http.localhost/500.html', 'new words');
    $switcher->deactivate(['static_cache' => $state]);

    expect(File::get($root . '/error/http.localhost/404.html'))->toBe('not found here')
        ->and(File::get($root . '/error/http.localhost/500.html'))->toBe('new words')
        ->and(File::exists($root . '/http.localhost/plan-your-visit.html'))->toBeFalse();
});

it('starts with an empty folder when a stored copy cannot be removed', function (): void {
    $root = config('filesystems.disks.page_cache.root');
    File::ensureDirectoryExists($root);
    File::put($root . '/index.html', 'old words');

    $files = new class extends Filesystem
    {
        #[Override]
        public function delete($paths): bool
        {
            return ! str_contains(implode(' ', (array) $paths), '.capell-live-') && parent::delete($paths);
        }
    };
    $switcher = new LockdownStaticCacheSwitcher($files, new MultiNodeTopologyGuard, new ReleaseRootWriteGuard);
    $state = $switcher->activate();
    $switcher->deactivate(['static_cache' => $state]);

    expect(File::exists($root))->toBeFalse()
        ->and(File::get($state['preserved_root'] . '/index.html'))->toBe('old words');
});

it('refuses to mutate a single node page cache in a multi-node installation', function (): void {
    config()->set('capell.multi_node', true);
    $root = config('filesystems.disks.page_cache.root');
    File::ensureDirectoryExists($root);
    File::put($root . '/index.html', '<h1>Live home</h1>');

    $switcher = new LockdownStaticCacheSwitcher(
        new Filesystem,
        new MultiNodeTopologyGuard,
        new ReleaseRootWriteGuard,
    );

    expect(fn (): array => $switcher->activate())
        ->toThrow(RuntimeException::class, 'Lockdown static cache activation cannot run while CAPELL_MULTI_NODE=true');

    expect(File::get($root . '/index.html'))->toBe('<h1>Live home</h1>');
});

it('refuses to restore a single node page cache in a multi-node installation', function (): void {
    config()->set('capell.multi_node', true);
    $root = config('filesystems.disks.page_cache.root');
    File::ensureDirectoryExists($root);
    File::put($root . '/index.html', '<h1>Lockdown</h1>');

    $switcher = new LockdownStaticCacheSwitcher(
        new Filesystem,
        new MultiNodeTopologyGuard,
        new ReleaseRootWriteGuard,
    );

    expect(function () use ($root, $switcher): void {
        $switcher->deactivate(['static_cache' => ['root' => $root]]);
    })
        ->toThrow(RuntimeException::class, 'Lockdown static cache deactivation cannot run while CAPELL_MULTI_NODE=true');

    expect(File::get($root . '/index.html'))->toBe('<h1>Lockdown</h1>');
});

it('refuses to mutate a page cache inside an immutable release root', function (): void {
    config()->set('capell.release_root_mode', 'immutable');
    $root = config('filesystems.disks.page_cache.root');
    File::ensureDirectoryExists($root);
    File::put($root . '/index.html', '<h1>Live home</h1>');

    $switcher = new LockdownStaticCacheSwitcher(
        new Filesystem,
        new MultiNodeTopologyGuard,
        new ReleaseRootWriteGuard,
    );

    expect(fn (): array => $switcher->activate())
        ->toThrow(RuntimeException::class, 'Switching the lockdown page cache is blocked because CAPELL_RELEASE_ROOT_MODE is immutable');

    expect(File::get($root . '/index.html'))->toBe('<h1>Live home</h1>');
});

it('puts the live page cache back when writing the lockdown cache fails', function (): void {
    // Bug caught: a failed write left the live cache moved aside, so the public site served nothing.
    $root = config('filesystems.disks.page_cache.root');
    File::ensureDirectoryExists($root . '/about');
    File::put($root . '/index.html', '<h1>Live home</h1>');
    File::put($root . '/about/index.html', '<h1>Live about</h1>');

    $failingFiles = new class extends Filesystem
    {
        #[Override]
        public function put($path, $contents, $lock = false): bool|int
        {
            return str_ends_with((string) $path, 'about/index.html') ? false : parent::put($path, $contents, $lock);
        }
    };

    $switcher = new LockdownStaticCacheSwitcher($failingFiles, new MultiNodeTopologyGuard, new ReleaseRootWriteGuard);

    expect(fn (): array => $switcher->activate())->toThrow(RuntimeException::class, 'The lockdown page cache could not be written.')
        ->and(File::get($root . '/index.html'))->toBe('<h1>Live home</h1>')
        ->and(File::get($root . '/about/index.html'))->toBe('<h1>Live about</h1>')
        ->and(File::exists($root . '/.capell-lockdown-cache.json'))->toBeFalse()
        ->and(glob($root . '.capell-live-*'))->toBe([]);
});

it('writes the closed page in the language of the default site, not in that of whoever closes it', function (string $admin, string $code, string $locale, string $tag, string $words): void {
    app()->setLocale($admin);
    $language = Language::factory()->forCountry($code, $locale, $code, $code)->create();
    Site::factory()->default()->create(['language_id' => $language->id]);
    $root = config('filesystems.disks.page_cache.root');

    new LockdownStaticCacheSwitcher(new Filesystem, new MultiNodeTopologyGuard, new ReleaseRootWriteGuard)->activate();

    expect(File::get($root . '/index.html'))->toContain('<html lang="' . $tag . '">')->toContain('<p>' . $words . '</p>');
})->with([
    'a German site' => ['en', 'de', 'de_DE', 'de-DE', 'Diese Website ist vorübergehend nicht erreichbar.'],
    'an English site' => ['de', 'en', 'en_GB', 'en-GB', 'This site is temporarily unavailable.'],
]);
