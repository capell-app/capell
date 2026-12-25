<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Editor\StoredHtml;

use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Support\Facades\FilamentAsset;
use Tiptap\Core\Extension;

/** Lets the editor in the browser carry the notes that {@see StoredHtmlDocument} leaves in a document. */
final class StoredHtmlPlugin implements RichContentPlugin
{
    /** @return array<Extension> */
    public function getTipTapPhpExtensions(): array
    {
        return [new LooseBlock, new TableCaption];
    }

    /** @return array<string> */
    public function getTipTapJsExtensions(): array
    {
        return [FilamentAsset::getScriptSrc('rich-content-plugins/stored-html', 'capell-admin')];
    }

    /** @return array<RichEditorTool> */
    public function getEditorTools(): array
    {
        return [];
    }

    /** @return array<Action> */
    public function getEditorActions(): array
    {
        return [];
    }
}
