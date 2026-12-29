<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Commands;

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\Editor\TinyMceFiles;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Core\Facades\CapellCore;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Override;
use ReflectionClass;

final class AdminAssetPublicationTest extends AdminTestCase
{
    public function test_publishes_all_admin_assets_before_installing_or_integrating_the_panel(): void
    {
        CapellCore::markPackageUninstalled(AdminServiceProvider::$packageName);

        $this->assertFalse(CapellCore::getPackage(AdminServiceProvider::$packageName)->isInstalled());

        $panel = Panel::make()->id('plain-admin')->default()->path('admin');
        resolve(PanelRegistry::class)->register($panel);

        $this->assertFalse($panel->hasPlugin(CapellAdminPlugin::ID));

        $this->assertAdminAssetsArePublished();
    }

    public function test_publishes_the_same_assets_after_installed_plugin_registration(): void
    {
        CapellCore::markPackageInstalled(AdminServiceProvider::$packageName);

        $panel = Panel::make()->id('integrated-admin')->default()->path('admin');
        $panel->plugin(CapellAdminPlugin::make());

        resolve(PanelRegistry::class)->register($panel);

        $this->assertAdminAssetsArePublished();
    }

    /** @return list<class-string> */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values(array_filter(
            parent::getPackageProviders($app),
            static fn (string $provider): bool => $provider !== AdminPanelProvider::class,
        ));
    }

    private function assertAdminAssetsArePublished(): void
    {
        $originalPublicPath = public_path();
        $publicPath = storage_path('framework/testing/admin-assets-public-' . Str::uuid());
        app()->usePublicPath($publicPath);

        try {
            $this->assertSame(0, Artisan::call('filament:assets', ['--no-interaction' => true]));

            $providerFile = new ReflectionClass(AdminServiceProvider::class)->getFileName();
            $this->assertIsString($providerFile);
            $packagePath = dirname($providerFile, 3);
            $assets = [
                'css/capell-app/admin/admin-layer-order.css' => '/resources/css/filament/admin/layer-order.css',
                'css/capell-app/admin/capell-admin.css' => '/resources/css/capell-admin.css',
                'css/capell-app/admin/capell-panel.css' => '/resources/css/capell-panel.css',
                'js/capell-admin/rich-content-plugins/highlight.js' => '/publishes/build/js/filament/rich-content-plugins/highlight.js',
                'js/capell-admin/rich-content-plugins/stored-html.js' => '/publishes/build/js/filament/rich-content-plugins/stored-html.js',
                'js/capell-admin/text-images.js' => '/publishes/build/js/filament/text-images.js',
                'js/capell-admin/keep-newer-state.js' => '/publishes/build/js/filament/keep-newer-state.js',
                'js/capell-admin/components/capell-agent-admin.js' => '/publishes/build/js/agent/admin-bridge.js',
                'js/capell-admin/components/html-code-editor.js' => '/publishes/build/js/components/html-code-editor.js',
                'js/capell-admin/components/capell-repeater-tabs.js' => '/publishes/build/js/components/repeater-tabs.js',
                'js/capell-admin/components/capell-keyboard-shortcuts.js' => '/publishes/build/js/components/keyboard-shortcuts.js',
                'js/capell-admin/components/capell-content-lock-heartbeat.js' => '/publishes/build/js/components/content-lock-heartbeat.js',
                'js/capell-admin/components/capell-media-drop-upload.js' => '/publishes/build/js/components/media-drop-upload.js',
                'js/capell-admin/components/text-box.js' => '/publishes/build/js/components/text-box.js',
                'js/capell-admin/tinymce/langs/de.js' => '/resources/js/tinymce/de.js',
            ];

            foreach ($assets as $publicRelativePath => $sourceRelativePath) {
                $sourcePath = $packagePath . $sourceRelativePath;
                $publishedPath = public_path($publicRelativePath);

                $this->assertFileExists($sourcePath);
                $this->assertFileExists($publishedPath);
                $this->assertSame(File::get($sourcePath), File::get($publishedPath));
            }

            foreach (TinyMceFiles::assets() as $file) {
                $this->assertFileEquals((string) $file->getPath(), public_path('js/capell-admin/' . $file->getId() . '.js'));
            }

            $this->assertFileExists(public_path('js/capell-admin/tinymce/tinymce.min.js'));

            foreach ([
                FilamentAsset::getAlpineComponents(['capell-admin']),
                FilamentAsset::getScripts(['capell-admin']),
                FilamentAsset::getStyles([AdminServiceProvider::$packageName]),
            ] as $registeredAssets) {
                $this->assertNotEmpty($registeredAssets);

                foreach ($registeredAssets as $registeredAsset) {
                    $this->assertFileEquals((string) $registeredAsset->getPath(), $registeredAsset->getPublicPath());
                }
            }
        } finally {
            File::deleteDirectory($publicPath);
            app()->usePublicPath($originalPublicPath);
        }
    }
}
