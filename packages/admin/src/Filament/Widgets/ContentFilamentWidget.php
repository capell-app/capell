<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets;

use Capell\Admin\Contracts\Widgets\FilamentWidget;
use Capell\Admin\Enums\ContentMediaOrderingEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Components\Forms\SpatieMediaLibraryFileUpload;
use Capell\Core\Enums\MediaAlignment;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;

class ContentFilamentWidget implements FilamentWidget
{
    public static function getWidgetName(): string
    {
        return 'content';
    }

    public static function make(): Block
    {
        return Block::make('content')
            ->label(__('capell-admin::widget.content'))
            ->icon('heroicon-m-bars-3-bottom-left')
            ->schema([
                // A block that has just been added needs its identity before its picture is stored.
                Hidden::make('__capell.instance_id')
                    ->default(fn (): string => (string) Str::uuid()),

                ContentEditor::make(editor: CapellAdmin::settings()->html_editor)
                    ->hiddenLabel(),

                self::mediaUpload(),

                Select::make('mediaAlign')
                    ->label(__('capell-admin::widget.content_media_align'))
                    ->options(MediaAlignment::class)
                    ->native(false)
                    ->nullable(),

                Select::make('mediaOrdering')
                    ->label(__('capell-admin::widget.content_media_ordering'))
                    ->options(ContentMediaOrderingEnum::options())
                    ->default('before')
                    ->native(false),
            ]);
    }

    private static function mediaUpload(): Field
    {
        // Stored names stay generated: an uploaded file's own name could
        // overwrite another site's image in a shared directory.
        $field = MediaLibraryFileUpload::make('media')
            ->label(__('capell-admin::widget.content_media'));

        // A package's own picker keeps a reference in the block itself, so only the library box needs telling.
        if ($field instanceof SpatieMediaLibraryFileUpload) {
            $field->keptPerBlock(static fn (Get $get): mixed => $get('__capell.instance_id'));
        }

        return $field;
    }
}
