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
use Capell\Frontend\Support\View\ThemeChainResolver;
use Capell\Tests\Support\ScriptFixture;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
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
    $this->files->write('package-views/from-package.blade.php', 'Shown by another package');
    View::addNamespace('capell', $this->files->root . '/package-views');
    activateScaffoldedTheme('studio-south', $this->files->root);

    $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])->assertOk();

    expect(view('capell::from-package')->render())->toBe('Shown by another package');
});
