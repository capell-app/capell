<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor;

use Capell\Admin\Filament\Components\Forms\Editor\Concerns\PublishesDraftImages;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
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
            ->refuseLostImages();
    }

    /**
     * A plugin's own link box still replaces this one, as it would replace Filament's.
     *
     * @return array<Action>
     */
    #[Override]
    public function getDefaultActions(): array
    {
        $actions = parent::getDefaultActions();
        $link = array_find_key($actions, static fn (Action $action): bool => $action->getName() === 'link');

        if ($link !== null) {
            $actions[$link] = LinkBox::make();
        }

        return $actions;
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
                    ...($this->hasFileAttachments(default: true) ? ['attachFiles'] : []),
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
