<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Contracts\Pages\PageWordsEditor;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\TextBoxWords;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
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
 * words are, with the button that goes there when the editor names one, and the boxes below it. They are closed on a page
 * visitors see; on one they have never seen, somebody is still writing it. The button is left
 * out where the editor does not open, on a copy that waits in a workspace for example. A box that holds
 * words is never closed away: while any of them does, all of them show.
 */
final class TextBoxesFold
{
    /**
     * Whether a value of the form holds words, asked in the browser: the same answer as TextBoxWords gives on the
     * server. No double quote may stand in it, because it is printed inside an attribute.
     */
    public const string HOLDS_WORDS = <<<'JS'
        function holdsWords(value) {
            if (typeof value === 'string') {
                return /<(img|picture|video|audio|iframe|embed|object|svg|hr|table|form|input|button)\b/i.test(value)
                    || value.replace(/<[^>]*>/g, '').replace(/&(nbsp|#160|#xA0);|[\s\u00A0\u200B\uFEFF]/gi, '') !== '';
            }

            if (typeof value !== 'object' || Object.keys(value ?? {}).length === 0) {
                return false;
            }

            if (value.type === 'doc' || value.type === 'paragraph') {
                return Array.isArray(value.content) && value.content.some((part) => holdsWords(part));
            }

            if (value.type === 'text') {
                return holdsWords(value.text ?? null);
            }

            return value.type !== 'hardBreak';
        }
        JS;

    /**
     * Opens the boxes when words arrive in one of them. Filament prints a section's extra attributes on the wrapper
     * around the section, and the section keeps whether it is closed in an element of its own inside that wrapper,
     * so the wrapper asks that element to open with the event it listens for. A watch on the form's data also runs
     * when the server sends the same data back, so only a value that holds words opens anything.
     */
    public const string OPEN_ON_WORDS = <<<'JS'
        (() => {
            __HOLDS_WORDS__
            const boxes = $el;
            [__PATHS__].forEach((path) => $wire.$watch(path, (value) => {
                if (holdsWords(value)) {
                    boxes.querySelector('section')?.dispatchEvent(new CustomEvent('expand'));
                }
            }));
        })()
        JS;

    /** Fields that hold a choice, not words. */
    private const array CHOICES = [Checkbox::class, Hidden::class, Radio::class, Select::class, Toggle::class, ToggleButtons::class];

    /** @param  array<int, mixed>  $textBoxes */
    public static function around(array $textBoxes, PageWordsEditor $editor, ?string $editorUrl): Section
    {
        return Section::make($editor->wordsNotice())
            ->compact()
            ->columnSpanFull()
            ->collapsible()
            ->collapsed(static fn (Section $component): bool => self::isSeen($component->getLivewire()) && ! self::holdsWords($component))
            ->headerActions($editorUrl === null || $editor->buttonLabel() === '' ? [] : [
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

    /** The component's own record is a translation, so the page is asked of the form. */
    private static function isSeen(object $form): bool
    {
        $page = $form instanceof EditPage ? $form->getRecord() : null;

        return ! $page instanceof Publishable || $page->publishVisibilityState() !== PublishVisibilityStateEnum::draft;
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
        $paths = implode(', ', array_map(
            // In single quotes: a double quote would end the attribute this is printed in.
            static fn (Field $field): string => "'" . addcslashes((string) $field->getStatePath(), "'\\") . "'",
            self::textFields($section),
        ));

        return strtr(self::OPEN_ON_WORDS, ['__HOLDS_WORDS__' => self::HOLDS_WORDS, '__PATHS__' => $paths]);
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
