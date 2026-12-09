<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor;

use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Illuminate\Support\Js;
use Override;

/**
 * Filament swaps a group's button for the icon of whichever tool is active, and
 * "align start" is active on ordinary text, so More would read as an alignment menu.
 */
final class MoreToolbarButtonGroup extends ToolbarButtonGroup
{
    /**
     * @param  array<RichEditorTool>  $resolvedButtons
     */
    #[Override]
    protected function buildTriggerEffect(array $resolvedButtons, string $defaultContent): string
    {
        return 'triggerContent = ' . Js::from($defaultContent)->toHtml();
    }

    /**
     * @param  array<RichEditorTool>  $resolvedButtons
     */
    #[Override]
    protected function buildGroupActiveExpression(array $resolvedButtons): string
    {
        return parent::buildGroupActiveExpression(array_filter(
            $resolvedButtons,
            static fn (RichEditorTool $button): bool => $button->getName() !== 'alignStart',
        ));
    }
}
