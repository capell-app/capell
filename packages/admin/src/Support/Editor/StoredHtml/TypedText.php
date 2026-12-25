<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Editor\StoredHtml;

use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Closure;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;

/**
 * Text that arrives while a form is open is typed text, wherever it is put: into a text box, or into anything
 * above one, such as a row of a list or the whole form. Every text box at or below that place writes it by the
 * rules of the editor, so only text that was loaded from the store keeps a note of how it was written.
 */
final class TypedText
{
    /** What to do once the text is in the form, or nothing when no text box could hold it as it came. */
    public static function arriving(mixed $livewire, mixed $path, mixed $value): ?Closure
    {
        if (! $livewire instanceof HasSchemas || ! is_string($path) || ! self::holdsMarkup($value)) {
            return null;
        }

        return static function () use ($livewire, $path): void {
            self::read($livewire, $path);
        };
    }

    public static function read(HasSchemas $livewire, string $path): void
    {
        // Filament's trait has it, its contract does not.
        if (! method_exists($livewire, 'getCachedSchemas')) {
            return;
        }

        /** @var array<string, Schema> $schemas */
        $schemas = $livewire->getCachedSchemas();

        foreach ($schemas as $schema) {
            foreach ($schema->getFlatFields(withHidden: true) as $field) {
                if (! $field instanceof RichEditor) {
                    continue;
                }

                $fieldPath = (string) $field->getStatePath();

                if ($fieldPath === $path || str_starts_with($fieldPath, $path . '.')) {
                    $field->readTypedText();
                }
            }
        }
    }

    /** Plain words need no look at the form: the editor writes them the same way whenever it reads them. */
    private static function holdsMarkup(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, '<');
        }

        if (! is_array($value)) {
            return false;
        }

        $holdsMarkup = false;

        array_walk_recursive($value, static function (mixed $leaf) use (&$holdsMarkup): void {
            $holdsMarkup = $holdsMarkup || (is_string($leaf) && str_contains($leaf, '<'));
        });

        return $holdsMarkup;
    }
}
