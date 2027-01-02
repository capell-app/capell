<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor;

use Capell\Admin\Actions\GetTextImageLimitAction;
use Capell\Admin\Filament\Components\Forms\Editor\Concerns\PublishesDraftImages;
use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlDocument;
use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlPlugin;
use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlStateCast;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\RichEditor\StateCasts\RichEditorStateCast;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Override;

class RichEditor extends Forms\Components\RichEditor
{
    use PublishesDraftImages;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.content'))
            ->textColors([])
            ->refuseLostImages()
            ->tools([ImageBox::tool()])
            ->plugins([new StoredHtmlPlugin])
            ->extraAttributes(static fn (self $component): array => ImageBox::pastedPhotoAttributes($component), merge: true);
    }

    /** @return array<StateCast> */
    #[Override]
    public function getDefaultStateCasts(): array
    {
        return array_map(
            fn (StateCast $cast): StateCast => $cast instanceof RichEditorStateCast ? new StoredHtmlStateCast($this) : $cast,
            parent::getDefaultStateCasts(),
        );
    }

    /** Text that arrives while the form is open is not stored text, so the editor writes it. */
    #[Override]
    public function callAfterStateUpdated(bool $shouldBubbleToParents = true): static
    {
        $this->readTypedText();

        return parent::callAfterStateUpdated($shouldBubbleToParents);
    }

    /** Text that is not yet a document of the editor becomes one, without a note of how it was written. */
    public function readTypedText(): static
    {
        $state = $this->getRawState();

        if (is_string($state)) {
            $this->rawState(StoredHtmlDocument::typed(new StoredHtmlStateCast($this)->read($state)));
        }

        return $this;
    }

    /** The same as for any other picture of the site: whichever of its limits is the smallest. */
    #[Override]
    public function getFileAttachmentsMaxSize(): int
    {
        return min(LibraryUploadRule::maximumKilobytes(), GetTextImageLimitAction::run(parent::getFileAttachmentsMaxSize()));
    }

    /**
     * A plugin's own link or image box still replaces these, as it would replace Filament's.
     *
     * @return array<Action>
     */
    #[Override]
    public function getDefaultActions(): array
    {
        return array_map(static fn (Action $action): Action => match ($action->getName()) {
            'link' => LinkBox::make(),
            'attachFiles' => ImageBox::make(),
            default => $action,
        }, parent::getDefaultActions());
    }

    /**
     * The tools writers reach for stay on the bar; everything else Filament
     * offers sits under More.
     *
     * @return array<array<string | ToolbarButtonGroup>>
     */
    #[Override]
    public function getDefaultToolbarButtons(): array
    {
        return [
            ['bold', 'italic', 'link'],
            ['h2', 'h3'],
            ['bulletList', 'orderedList'],
            ...($this->hasFileAttachments(default: true) ? [['attachFiles']] : []),
            [
                MoreToolbarButtonGroup::make((string) __('capell-admin::button.more'), [
                    'underline',
                    'strike',
                    'subscript',
                    'superscript',
                    'alignStart',
                    'alignCenter',
                    'alignEnd',
                    'blockquote',
                    'codeBlock',
                    'table',
                    ...(filled($this->getCustomBlocks()) ? ['customBlocks'] : []),
                    ...(filled($this->getMergeTags()) ? ['mergeTags'] : []),
                    'undo',
                    'redo',
                ])
                    ->textualButtons()
                    ->icon('heroicon-m-ellipsis-horizontal'),
            ],
        ];
    }
}
