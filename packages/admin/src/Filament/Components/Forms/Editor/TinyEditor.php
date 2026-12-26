<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor;

use Capell\Admin\Filament\Components\Forms\Editor\Concerns\PublishesDraftImages;
use Capell\Admin\Support\Editor\TinyMceFiles;
use Filament\Support\Facades\FilamentAsset;
use Override;

class TinyEditor extends \AmidEsfahani\FilamentTinyEditor\TinyEditor
{
    use PublishesDraftImages;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->minHeight(300)
            ->refuseLostImages();
    }

    #[Override]
    public function getInterfaceLanguage(): string
    {
        $language = parent::getInterfaceLanguage();

        return TinyMceFiles::languageUrl($language) === null ? 'en' : $language;
    }

    /** @param  string  $lang */
    #[Override]
    public function getLanguageURL($lang): string
    {
        return TinyMceFiles::languageUrl($lang) ?? '';
    }

    /** The package's box, started by Capell's component, which first loads TinyMCE and then the labels it names. */
    #[Override]
    public function toHtml(): string
    {
        $component = 'x-load-src="' . e(FilamentAsset::getAlpineComponentSrc('text-box', TinyMceFiles::PACKAGE)) . '"'
            . ' data-tinymce="' . e(TinyMceFiles::scriptUrl()) . '"'
            . ' data-tinyeditor="' . e(FilamentAsset::getAlpineComponentSrc('tinyeditor', 'amidesfahani/filament-tinyeditor')) . '"';

        return (string) preg_replace_callback_array([
            '/\bx-load-src="[^"]*"/' => static fn (): string => $component,
            '/\bx-load-js="[^"]*"/' => static fn (): string => '',
        ], parent::toHtml());
    }
}
