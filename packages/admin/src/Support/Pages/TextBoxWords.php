<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

/**
 * Whether a text box holds something a person put there. An editor that was only opened leaves an
 * empty paragraph behind, which is not words. Anything not known to be empty counts as words, so
 * nobody's text is taken for an empty box.
 */
final class TextBoxWords
{
    /** Tags that show something without any text in them. */
    private const array SHOWN_WITHOUT_TEXT = ['img', 'picture', 'video', 'audio', 'iframe', 'embed', 'object', 'svg', 'hr', 'table', 'form', 'input', 'button'];

    public static function areIn(mixed $state): bool
    {
        return match (true) {
            is_string($state) => self::inString($state),
            is_array($state) => self::inArray($state),
            default => false,
        };
    }

    private static function inString(string $state): bool
    {
        if (preg_match('/\A\s*[\[{]/', $state) === 1) {
            $decoded = json_decode($state, true);

            if (is_array($decoded)) {
                return self::inArray($decoded);
            }
        }

        $text = html_entity_decode(strip_tags($state, self::SHOWN_WITHOUT_TEXT), ENT_QUOTES | ENT_HTML5);

        // Text that is not valid UTF-8 cannot be read here, so it counts as words.
        return preg_replace('/[\s\x{A0}\x{200B}\x{FEFF}]+/u', '', $text) !== '';
    }

    /** @param  array<array-key, mixed>  $state */
    private static function inArray(array $state): bool
    {
        if ($state === []) {
            return false;
        }

        return match ($state['type'] ?? null) {
            // A rich text document as the editor keeps it while the form is open.
            'doc', 'paragraph' => is_array($state['content'] ?? null) && array_any($state['content'], self::areIn(...)),
            'text' => self::areIn($state['text'] ?? null),
            'hardBreak' => false,
            // Content blocks, or a part of a document that shows something.
            default => true,
        };
    }
}
