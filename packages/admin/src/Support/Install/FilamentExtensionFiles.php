<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Install;

use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Core\Contracts\AdminExtensionFiles;
use Filament\Facades\Filament;
use Filament\Support\Assets\Asset;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Override;
use RuntimeException;

final readonly class FilamentExtensionFiles implements AdminExtensionFiles
{
    public function __construct(private AdminRuntimeActivator $runtime, private Filesystem $files) {}

    #[Override]
    public function publish(): void
    {
        $this->registerPanels();

        $exitCode = Artisan::call('filament:assets');

        throw_if($exitCode !== 0, RuntimeException::class, sprintf('filament:assets exited with %d. %s', $exitCode, trim(Artisan::output())));
    }

    /** The same files `filament:assets` copies. */
    #[Override]
    public function files(): array
    {
        $this->registerPanels();
        $files = [];

        foreach ([...FilamentAsset::getAlpineComponents(), ...FilamentAsset::getScripts(), ...FilamentAsset::getStyles(), ...FilamentAsset::getThemes()] as $asset) {
            /** @var Asset $asset */
            if (! $asset->isRemote() && $asset->getPath() !== null) {
                $files[] = ['package' => $asset->getPackage(), 'from' => $asset->getPath(), 'to' => $asset->getPublicPath()];
            }
        }

        foreach (FilamentAsset::getFonts() as $font) {
            foreach ($font->getPath() === null ? [] : $this->files->allFiles($font->getPath()) as $file) {
                if ($file->getExtension() !== 'js') {
                    $files[] = ['package' => $font->getPackage(), 'from' => $file->getPathname(), 'to' => $font->getPublicPath() . DIRECTORY_SEPARATOR . $file->getFilename()];
                }
            }
        }

        return $files;
    }

    /** A plugin registers its files when its panel is made, which the console otherwise leaves out. */
    private function registerPanels(): void
    {
        $this->runtime->activate();
        Filament::getPanels();
    }
}
