<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Filament\Components\Forms\CapellSelect;
use Capell\Core\Enums\PageEditingMode;
use Override;

/**
 * The one choice of what a page's form offers: body, layout, or both. On a page
 * type it is the default for its pages; on a page it overrides the page type.
 */
class PageEditingModeSelect extends CapellSelect
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.editing_mode'))
            ->options(self::modeOptions())
            ->selectablePlaceholder(false);
    }

    /** @return array<string, string> */
    public static function modeOptions(): array
    {
        $options = [];

        foreach (PageEditingMode::cases() as $mode) {
            $options[$mode->value] = self::modeLabel($mode);
        }

        return $options;
    }

    public static function modeLabel(PageEditingMode $mode): string
    {
        return match ($mode) {
            PageEditingMode::Simple => __('capell-admin::form.editing_mode_options.simple'),
            PageEditingMode::SimpleVisual => __('capell-admin::form.editing_mode_options.simple_visual'),
            PageEditingMode::LayoutFirst => __('capell-admin::form.editing_mode_options.layout_first'),
        };
    }

    /** For a page type: always one of the three, the default until someone chooses. */
    public function forBlueprint(): static
    {
        return $this->default(PageEditingMode::default()->value)
            ->afterStateHydrated(function (self $component, mixed $state): void {
                if (! PageEditingMode::fromValue($state) instanceof PageEditingMode) {
                    $component->state(PageEditingMode::default()->value);
                }
            });
    }

    /**
     * For one page: empty follows the page type, whose choice the empty option names.
     */
    public function forPage(PageEditingMode $pageTypeMode): static
    {
        return $this->selectablePlaceholder()
            ->placeholder(__('capell-admin::form.editing_mode_follow_page_type', [
                'mode' => self::modeLabel($pageTypeMode),
            ]));
    }
}
