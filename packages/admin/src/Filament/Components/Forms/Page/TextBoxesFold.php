<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Contracts\Pages\PageWordsEditor;
use Capell\Admin\Support\Pages\TextBoxWords;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;

/**
 * The text boxes of a page whose words are in a package's editor: one line that says where the
 * words are, with the button that goes there, and the boxes closed below it. A box that holds
 * words is never closed away: while any of them does, all of them show.
 */
final class TextBoxesFold
{
    /** Fields that hold a choice, not words. */
    private const array CHOICES = [Checkbox::class, Hidden::class, Radio::class, Select::class, Toggle::class, ToggleButtons::class];

    /** @param  array<int, mixed>  $textBoxes */
    public static function around(array $textBoxes, PageWordsEditor $editor, string $editorUrl): Section
    {
        return Section::make($editor->wordsNotice())
            ->compact()
            ->columnSpanFull()
            ->collapsible()
            ->collapsed(static fn (Section $component): bool => ! self::holdsWords($component))
            ->headerActions([
                Action::make('openWordsEditor')
                    ->label($editor->buttonLabel())
                    ->color('gray')
                    ->size('sm')
                    ->url($editorUrl),
            ])
            // A page type can leave the page form without any text box.
            ->visible(static fn (Section $component): bool => ($component->getChildSchema()?->getComponents() ?? []) !== [])
            ->extraAttributes(static fn (Section $component): array => [
                'data-capell-text-boxes' => true,
                // Words that arrive while the form is open, from an earlier version for example, open the boxes too.
                'x-init' => self::openOnWords($component),
            ])
            ->schema(array_values($textBoxes));
    }

    private static function holdsWords(Section $section): bool
    {
        return array_any(
            self::textFields($section),
            static fn (Field $field): bool => TextBoxWords::areIn(data_get($field->getLivewire(), $field->getStatePath())),
        );
    }

    private static function openOnWords(Section $section): string
    {
        return implode(' ', array_map(
            static fn (Field $field): string => sprintf('$wire.$watch(%s, () => { isCollapsed = false });', json_encode($field->getStatePath(), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP)),
            self::textFields($section),
        ));
    }

    /** @return list<Field> */
    private static function textFields(Section $section): array
    {
        return array_values(array_filter(
            $section->getChildSchema()?->getFlatFields() ?? [],
            static fn (Field $field): bool => ! array_any(self::CHOICES, static fn (string $choice): bool => $field instanceof $choice),
        ));
    }
}
