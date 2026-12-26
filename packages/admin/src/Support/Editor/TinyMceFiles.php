<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Editor;

use AmidEsfahani\FilamentTinyEditor\TinyEditor as PackageTextBox;
use Capell\Admin\Filament\Components\Forms\Editor\TinyEditor;
use Composer\InstalledVersions;
use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Assets\AssetManager;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;

/**
 * The files of the TinyMCE text box, which the site serves itself.
 *
 * They are ordinary Filament assets, so `filament:assets` copies them on install, on `capell:upgrade` and after an
 * update with Composer. TinyMCE finds its other files next to its own, so each keeps its place under `tinymce/`. Its
 * styles are the script form TinyMCE ships for that, because Filament puts scripts and styles in separate folders.
 */
final class TinyMceFiles
{
    public const string PACKAGE = 'capell-admin';

    private const string BOX = 'amidesfahani/filament-tinyeditor';

    /** Languages with labels in Capell. English is TinyMCE's own. */
    private const array LANGUAGES = ['de'];

    private const string NO_LICENCE = 'no-api-key';

    /** @return list<Js> */
    public static function assets(): array
    {
        $tinyMce = InstalledVersions::isInstalled('tinymce/tinymce') ? InstalledVersions::getInstallPath('tinymce/tinymce') : null;

        if ($tinyMce === null) {
            return [];
        }

        $files = [
            'tinymce.min',
            'themes/silver/theme.min',
            'models/dom/model.min',
            'icons/default/icons.min',
            'plugins/emoticons/js/emojis.min',
            'plugins/help/js/i18n/keynav/en',
        ];

        foreach (self::LANGUAGES as $language) {
            $files[] = 'plugins/help/js/i18n/keynav/' . $language;
        }

        foreach (glob($tinyMce . '/plugins/*/plugin.min.js') ?: [] as $plugin) {
            $files[] = 'plugins/' . basename(dirname($plugin)) . '/plugin.min';
        }

        foreach (self::skins() as $skin) {
            $files[] = sprintf('skins/ui/%s/skin', $skin);
            $files[] = sprintf('skins/ui/%s/content', $skin);
        }

        foreach (self::contentStyles() as $style) {
            $files[] = sprintf('skins/content/%s/content', $style);
        }

        $assets = [];

        foreach ($files as $file) {
            if (is_file($tinyMce . '/' . $file . '.js')) {
                $assets[] = Js::make('tinymce/' . $file, $tinyMce . '/' . $file . '.js')->loadedOnRequest();
            }
        }

        foreach (self::LANGUAGES as $language) {
            $assets[] = Js::make('tinymce/langs/' . $language, dirname(__DIR__, 3) . sprintf('/resources/js/tinymce/%s.js', $language))->loadedOnRequest();
        }

        return $assets;
    }

    /** The package puts TinyMCE on every admin page. The text box asks for it where it is shown. */
    public static function loadOnlyWithTheBox(): void
    {
        FilamentAsset::resolved(static function (AssetManager $assets): void {
            foreach ([...$assets->getScripts([self::BOX]), ...$assets->getStyles([self::BOX])] as $asset) {
                $asset->loadedOnRequest();
            }
        });

        // An application may use the package's own box in its forms. That one expects TinyMCE on the page.
        app()->bind(PackageTextBox::class, TinyEditor::class);
    }

    /** Whether the files the box starts with are in the public folder. Files on another address cannot be looked for. */
    public static function areCopied(): bool
    {
        if (filled(config('app.asset_url'))) {
            return true;
        }

        $needed = self::comesFromTinyMce() ? ['text-box'] : ['text-box', 'tinymce/tinymce.min'];

        return array_all([...FilamentAsset::getAlpineComponents([self::PACKAGE]), ...FilamentAsset::getScripts([self::PACKAGE])], fn (AlpineComponent|Js $asset): bool => ! in_array($asset->getId(), $needed, true) || is_file($asset->getPublicPath()));
    }

    /** Where the box loads TinyMCE from: this site, or TinyMCE's own service where the site has a licence key for it. */
    public static function scriptUrl(): string
    {
        return self::comesFromTinyMce()
            ? FilamentAsset::getScriptSrc('tinymce', self::BOX)
            : self::url('tinymce.min');
    }

    public static function comesFromTinyMce(): bool
    {
        $key = config('filament-tinyeditor.version.licence_key', self::NO_LICENCE);

        return is_string($key) && $key !== '' && $key !== self::NO_LICENCE;
    }

    /** The labels for a language: the file the site names, else Capell's own, else none, and the box is in English. */
    public static function languageUrl(string $language): ?string
    {
        $named = (array) config('filament-tinyeditor.languages', []);
        // The box asks for fr-FR. A site may name it so, in the older spelling fr_FR, or as fr.
        $url = $named[$language] ?? $named[str_replace('-', '_', $language)] ?? $named[explode('-', $language)[0]] ?? null;

        if (is_string($url) && $url !== '') {
            return $url;
        }

        return in_array($language, self::LANGUAGES, true) ? self::url('langs/' . $language) : null;
    }

    /** Filament adds its own version to the address, which stays the same when only TinyMCE is updated. */
    private static function url(string $file): string
    {
        return FilamentAsset::getScriptSrc('tinymce/' . $file, self::PACKAGE)
            . '&tinymce=' . rawurlencode((string) InstalledVersions::getPrettyVersion('tinymce/tinymce'));
    }

    /** @return list<string> */
    private static function skins(): array
    {
        return self::withChosen(['oxide', 'oxide-dark'], config('filament-tinyeditor.skins.ui'));
    }

    /** @return list<string> */
    private static function contentStyles(): array
    {
        return self::withChosen(['default', 'dark'], config('filament-tinyeditor.skins.content'));
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function withChosen(array $names, mixed $chosen): array
    {
        return is_string($chosen) && preg_match('/^[a-z0-9-]+$/', $chosen) === 1 ? array_values(array_unique([...$names, $chosen])) : $names;
    }
}
