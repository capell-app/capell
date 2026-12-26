<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor;

use Capell\Admin\Support\Media\LibraryUploadRule;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\Actions\AttachFilesAction;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Forms\Components\TextInput;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Js;

/**
 * The box behind "Add image" in a text box, and the words for photos that are
 * pasted or dropped into the text instead.
 */
final class ImageBox
{
    public static function make(): Action
    {
        return AttachFilesAction::make()
            ->label(__('capell-admin::image_box.add'))
            ->modalHeading(static fn (array $arguments): string => self::isNew($arguments)
                ? (string) __('capell-admin::image_box.add')
                : (string) __('capell-admin::image_box.edit'))
            ->modalSubmitActionLabel(static fn (array $arguments): string => self::isNew($arguments)
                ? (string) __('capell-admin::image_box.add')
                : (string) __('capell-admin::image_box.save'))
            ->schema(static fn (array $arguments, RichEditor $component): array => [
                FileUpload::make('file')
                    ->label(self::isNew($arguments)
                        ? __('capell-admin::image_box.photo')
                        : __('capell-admin::image_box.replace'))
                    ->helperText(__('capell-admin::image_box.limit', ['limit' => self::limit($component)]))
                    ->acceptedFileTypes($component->getFileAttachmentsAcceptedFileTypes() ?? LibraryUploadRule::PICTURE_TYPES)
                    ->maxSize($component->getFileAttachmentsMaxSize())
                    ->storeFiles(false)
                    // Only a new upload is taken here, so no stored file is ever named or described.
                    ->preventFilePathTampering()
                    ->getUploadedFileUsing(static fn (): ?array => null)
                    ->required(self::isNew($arguments))
                    ->markAsRequired(false)
                    ->validationMessages(['required' => __('capell-admin::image_box.required', ['limit' => self::limit($component)])])
                    ->visible($component->hasFileAttachments()),
                TextInput::make('alt')
                    ->label(__('capell-admin::image_box.description'))
                    ->helperText(__('capell-admin::image_box.description_help'))
                    ->maxLength(1000),
            ]);
    }

    /** Started from the text rather than the button, so writing carries on in the text once the box closes. */
    public static function tool(): RichEditorTool
    {
        return RichEditorTool::make('attachFiles')
            ->label(__('capell-admin::image_box.add'))
            ->hiddenLabel(false)
            ->icon(Heroicon::Photo)
            ->activeKey('image')
            ->jsHandler("mountToolAction('attachFiles', { editorSelection, alt: \$getEditor().getAttributes('image')?.alt, id: \$getEditor().getAttributes('image')?.id, src: \$getEditor().getAttributes('image')?.src }, \$getEditor().view.dom)");
    }

    /** @return array<string, string> What the script for pasted and dropped photos reads from the page. */
    public static function pastedPhotoAttributes(RichEditor $component): array
    {
        if ($component->isDisabled() || ! $component->hasFileAttachments()) {
            return [];
        }

        $types = $component->getFileAttachmentsAcceptedFileTypes() ?? [];

        return [
            'x-load-js' => '[' . Js::from(FilamentAsset::getScriptSrc('text-images', 'capell-admin')) . ']',
            'data-text-images' => e(json_encode([
                'statePath' => $component->getStatePath(),
                'types' => $types,
                'maxBytes' => (int) $component->getFileAttachmentsMaxSize() * 1024,
                'messages' => [
                    'size' => __('capell-admin::image_box.problems.too_big', ['limit' => self::limit($component)]),
                    'type' => __('capell-admin::image_box.problems.type', ['types' => self::typeNames($types)]),
                    'failed' => __('capell-admin::image_box.problems.failed'),
                    'lost' => __('capell-admin::image_box.problems.lost'),
                    'uploading' => __('capell-admin::image_box.uploading'),
                ],
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /** @param  array<string, mixed>  $arguments */
    private static function isNew(array $arguments): bool
    {
        return blank($arguments['src'] ?? null);
    }

    /** In the megabytes a phone or computer shows, rounded down so it never promises too much. */
    private static function limit(RichEditor $component): string
    {
        $bytes = (int) $component->getFileAttachmentsMaxSize() * 1024;

        return (string) max(floor($bytes / 100_000) / 10, 0.1);
    }

    /** @param  array<string>  $types */
    private static function typeNames(array $types): string
    {
        return implode(', ', array_map(static fn (string $type): string => match ($type) {
            'image/jpeg' => 'JPG',
            'image/webp' => 'WebP',
            'image/svg+xml' => 'SVG',
            default => strtoupper((string) str($type)->afterLast('/')),
        }, $types));
    }
}
