<?php

declare(strict_types=1);

use Capell\Core\Enums\PackageRole;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Themes\ThemeChromeRegistry;
use Capell\Frontend\Actions\RenderHtmlContentAction;
use Capell\Frontend\Events\FrontendRenderPreparing;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\View\ThemeChainResolver;
use Capell\Tests\Support\ScriptFixture;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Console\Command\Command;

beforeEach(function (): void {
    config()->set('capell-frontend.html_cache', false);
    config()->set('capell-frontend.write_html_cache', false);
    Cache::flush();
    $this->files = new ScriptFixture;
});

afterEach(function (): void {
    $this->files->close();
});

/** Scaffolds a theme on the default theme's views, as `capell:make:theme` does, and makes it the live theme. */
function activateScaffoldedTheme(string $key, string $parentDirectory): string
{
    registerRolePackage('vendor/starter-theme', PackageRole::DefaultTheme);
    artisanCommand('capell:make:theme', [
        'theme' => $key,
        '--scaffold-only' => true,
        '--extends' => 'base',
        '--path' => $parentDirectory,
    ])->assertExitCode(Command::SUCCESS);

    $directory = $parentDirectory . '/' . $key . '-theme';
    $manifest = json_decode(File::get($directory . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $registry = new CapellPackageRegistry;
    $registry->fill([
        $manifest['name'] => CapellManifestData::fromArray($manifest),
        'vendor/base-theme' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/base-theme',
            surfaces: ['frontend'],
            overrides: ['kind' => 'theme', 'themeKey' => 'base'],
        )),
    ]);
    CapellCore::registerPackage($manifest['name'], path: $directory);
    app()->instance(ThemeChainResolver::class, new ThemeChainResolver($registry, cachePath: '/nonexistent/path.php'));

    $language = Language::factory()->english(isDefault: true)->create();
    resolve(ThemeChromeRegistry::class)->registerFooter('capell::footer.index', 'Footer');
    $theme = Theme::factory()->defaultMeta()->createOne(['key' => $key]);
    $theme->update(['meta' => [...(array) $theme->meta, 'footer_file' => 'capell::footer.index']]);

    $site = Site::factory()
        ->theme($theme)
        ->withTranslations($language, siteDomainData: ['domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true])
        ->create(['language_id' => $language->id]);
    Page::factory()->site($site)->home()->withTranslations($language, data: ['title' => 'Themed homepage'], slug: '/')->create(['meta' => null]);

    return $directory;
}

it('renders a page with the footer the scaffolded theme overrides', function (): void {
    $directory = activateScaffoldedTheme('studio-north', $this->files->root);
    $footer = $directory . '/resources/views/components/footer/index.blade.php';
    File::ensureDirectoryExists(dirname($footer));
    File::append($footer, '<p>Edited by the theme author</p>');

    $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
        ->assertOk()
        ->assertSee('Themed homepage')
        ->assertSee('class="studio-north-footer', false)
        ->assertSee('Edited by the theme author');
});

it('keeps the capell views other packages registered below the theme', function (): void {
    $this->files->write('package/resources/views/from-package.blade.php', 'Shown by another package');
    $this->files->write('package/resources/views/components/footer/index.blade.php', 'Footer from another package');
    CapellCore::registerPackage('vendor/other-package', path: $this->files->root . '/package');
    View::prependNamespace('capell', $this->files->root . '/package/resources/views');
    activateScaffoldedTheme('studio-south', $this->files->root);

    $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
        ->assertOk()
        ->assertSee('class="studio-south-footer', false)
        ->assertDontSee('Footer from another package');

    expect(view('capell::from-package')->render())->toBe('Shown by another package');
});

describe('a view the application overrides', function (): void {
    beforeEach(function (): void {
        $this->files->write('app-views/components/footer/index.blade.php', '<footer>Footer from the application</footer>');
        $this->publishedViews = resource_path('views/vendor/capell');
        expect(File::exists($this->publishedViews))->toBeFalse();
        activateScaffoldedTheme('studio-west', $this->files->root . '/themes');
    });

    afterEach(function (): void {
        File::deleteDirectory($this->publishedViews);
        File::deleteDirectory(resource_path('themes/studio-west'));
    });

    dataset('ways an application overrides a capell view', [
        'prependNamespace' => [function (string $views): void {
            View::prependNamespace('capell', $views);
        }],
        'addNamespace' => [function (string $views): void {
            View::addNamespace('capell', $views);
        }],
        'resources/views/vendor/capell' => [function (string $views, string $publishedViews): void {
            File::copyDirectory($views, $publishedViews);
            // Laravel looks in this directory whenever a package loads its views.
            app()->register(new class(app()) extends ServiceProvider
            {
                public function boot(): void
                {
                    $this->loadViewsFrom(dirname(__DIR__, 2) . '/resources/views', 'capell');
                }
            });
        }],
    ]);

    it('wins over the theme when it is added first', function (Closure $override): void {
        $override($this->files->root . '/app-views', $this->publishedViews);

        $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
            ->assertOk()
            ->assertSee('Footer from the application')
            ->assertDontSee('studio-west-footer');
    })->with('ways an application overrides a capell view');

    it('wins over the theme when it is added after the theme, in the same request', function (Closure $override): void {
        Event::listen(FrontendRenderPreparing::class, function () use ($override): void {
            $override($this->files->root . '/app-views', $this->publishedViews);
        });

        $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
            ->assertOk()
            ->assertSee('Footer from the application')
            ->assertDontSee('studio-west-footer');
    })->with('ways an application overrides a capell view');

    it('wins over the theme in a process that already rendered the theme', function (Closure $override): void {
        $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])->assertOk()->assertSee('studio-west-footer');

        $override($this->files->root . '/app-views', $this->publishedViews);

        $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
            ->assertOk()
            ->assertSee('Footer from the application')
            ->assertDontSee('studio-west-footer');
    })->with('ways an application overrides a capell view');

    it('wins over the view the application keeps for one theme, which wins over the theme', function (): void {
        File::ensureDirectoryExists(resource_path('themes/studio-west/components/footer'));
        File::put(resource_path('themes/studio-west/components/footer/index.blade.php'), '<footer>Footer for this theme</footer>');

        $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
            ->assertOk()
            ->assertSee('Footer for this theme')
            ->assertDontSee('studio-west-footer');

        View::addNamespace('capell', $this->files->root . '/app-views');

        $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
            ->assertOk()
            ->assertSee('Footer from the application')
            ->assertDontSee('Footer for this theme');
    });
});

it('shows a child theme view in place of its parent theme view', function (): void {
    $this->files->write('parent/resources/views/components/footer/index.blade.php', '<footer>Footer from the parent theme</footer>');
    CapellCore::registerPackage('vendor/base-theme', path: $this->files->root . '/parent');
    $footer = activateScaffoldedTheme('studio-east', $this->files->root . '/themes') . '/resources/views/components/footer/index.blade.php';

    $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
        ->assertOk()
        ->assertSee('class="studio-east-footer', false)
        ->assertDontSee('Footer from the parent theme');

    File::delete($footer);
    View::getFinder()->flush();

    $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])->assertOk()->assertSee('Footer from the parent theme');
});

// A theme prints the hero text of the home page as it is stored, and an old copy stored the editor's document.
it('serves the home page when a theme prints a hero text that is not text', function (array $hero, string $printed): void {
    $directory = activateScaffoldedTheme('studio-north', $this->files->root);
    $footer = $directory . '/resources/views/components/footer/index.blade.php';
    File::ensureDirectoryExists(dirname($footer));
    File::append($footer, '<div id="hero">{{ ' . RenderHtmlContentAction::class . '::run(data_get(' . Frontend::class . '::page()?->translation, "meta.hero")) }}</div>');
    $translation = Page::query()->firstOrFail()->translations()->firstOrFail();
    $translation->update(['meta' => [...(array) $translation->meta, 'hero' => $hero]]);

    $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])
        ->assertOk()
        ->assertSee('<div id="hero">' . $printed . '</div>', false);
})->with([
    'a stored editor document' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Come early']]]]], '<p>Come early</p>'],
    'anything else' => [['unexpected' => 'value'], ''],
]);
