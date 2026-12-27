<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Theme;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Override;

/** A colour of a theme: it shows what visitors see now, and one click gives a chosen colour back to the theme. */
final class ThemeColorPicker extends ColorPicker
{
    private ?Closure $ownColourUsing = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->hex()
            ->hexColor()
            ->live(debounce: 400)
            ->placeholder(__('capell-admin::theme-editor.options.themes_own_colour'))
            // The picker opens on a click or Enter. Opened by Tab as well, it lay over the Save button and took its click.
            ->extraAttributes(['class' => 'capell-theme-colour', 'x-on:focus.capture.stop' => ''])
            ->extraInputAttributes([
                'x-on:click' => 'isOpen() || $refs.panel.open($refs.input)',
                // A colour that is typed counts as soon as the field is left, also when the picker never opened.
                'x-on:change' => '$nextTick(() => commitState())',
            ])
            ->hintAction(
                Action::make('backToTheThemesOwn')
                    ->label(__('capell-admin::theme-editor.actions.back_to_own'))
                    ->visible(fn (self $component): bool => $component->isChosen())
                    ->action(fn (self $component): mixed => $component->state($component->getOwnColour())),
            );
    }

    public function ownColourUsing(Closure $callback): static
    {
        $this->ownColourUsing = $callback;

        return $this;
    }

    public function getOwnColour(): ?string
    {
        $colour = $this->ownColourUsing instanceof Closure ? $this->evaluate($this->ownColourUsing) : null;

        return is_string($colour) ? $colour : null;
    }

    public function isChosen(): bool
    {
        $colour = $this->getState();

        return is_string($colour) && $colour !== '' && strcasecmp($colour, $this->getOwnColour() ?? '') !== 0;
    }
}
