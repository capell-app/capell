<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Illuminate\Support\Str;

/**
 * The words in an autosave that are not on the page, ready to copy: one entry for each field, in the order of the form.
 */
final class KeptWords
{
    /** Parts of a form that name or place something, and hold nothing anybody wrote. */
    private const array NOT_WORDS = ['id', 'uuid', 'key', 'type', 'language_id', 'activeTab', 'src', 'href', 'rel', 'target', 'class', 'style', 'layout_id', 'blueprint_id', 'parent_id', 'site_id', 'visible_from', 'visible_until', 'created_at', 'updated_at'];

    /**
     * @param  array<array-key, mixed>  $kept  the form as it was autosaved
     * @param  array<array-key, mixed>  $page  the form as the page fills it now
     * @return list<array{label: string, text: string}>
     */
    public static function missingFrom(array $kept, array $page): array
    {
        $onPage = array_fill_keys(array_column(self::texts($page), 'text'), true);
        // A file added to an upload box is kept under the name of its upload, which is nobody's words.
        $uploads = is_array($kept['_capell_draft_uploads'] ?? null) ? $kept['_capell_draft_uploads'] : [];

        return array_values(array_filter(
            self::texts($kept),
            static fn (array $words): bool => ! isset($onPage[$words['text']]) && ! isset($uploads[$words['text']]),
        ));
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return list<array{label: string, text: string}>
     */
    private static function texts(array $state, string $field = ''): array
    {
        $texts = [];

        foreach ($state as $key => $value) {
            if (is_string($key) && (in_array($key, self::NOT_WORDS, true) || str_starts_with($key, '_'))) {
                continue;
            }

            // An item in a list has a number or an id of its own; the field it belongs to names it.
            $label = is_int($key) || preg_match('/\d/', $key) === 1 ? $field : $key;
            $text = match (true) {
                is_array($value) && ($value['type'] ?? null) === 'doc' => self::documentText($value),
                is_string($value) => self::plain($value),
                default => null,
            };

            if ($text === null && is_array($value)) {
                $texts = [...$texts, ...self::texts($value, $label)];
            } elseif ($text !== null && preg_match('/\p{L}/u', $text) === 1) {
                $texts[] = ['label' => Str::headline($label), 'text' => $text];
            }
        }

        return $texts;
    }

    /** @param  array<array-key, mixed>  $node */
    private static function documentText(array $node): string
    {
        $isParagraph = in_array($node['type'] ?? null, ['paragraph', 'heading', 'codeBlock'], true);
        $text = is_string($node['text'] ?? null) ? $node['text'] : '';

        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            $text .= is_array($child) ? self::documentText($child) : '';
        }

        if (($node['type'] ?? null) === 'hardBreak') {
            return "\n";
        }

        return ($node['type'] ?? null) === 'doc' ? trim($text) : $text . ($isParagraph ? "\n\n" : '');
    }

    /** Text kept as HTML reads as it does on the page, with a blank line between paragraphs. */
    private static function plain(string $text): string
    {
        if (! str_contains($text, '<')) {
            return trim($text);
        }

        $text = (string) preg_replace(['~<br\s*/?>~i', '~</(?:p|h[1-6]|li|blockquote|div)>~i'], ["\n", "\n\n"], $text);

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5));
    }
}
