<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Content;

/**
 * Copying a page once stored the text editor's document instead of the text. The upgrade puts that right,
 * but an older version, a kept draft or a backup can bring such a value back, and visitors must not read code.
 * This writes its words as plain HTML: every word and attribute escaped, and only ordinary kinds of address.
 * The admin reads the stored value in full, so opening and saving the page mends it for good.
 */
final class StoredEditorDocument
{
    private const array BLOCKS = [
        'paragraph' => 'p', 'blockquote' => 'blockquote', 'bulletList' => 'ul', 'orderedList' => 'ol', 'listItem' => 'li',
        'table' => 'table', 'tableRow' => 'tr', 'tableCell' => 'td', 'tableHeader' => 'th', 'codeBlock' => 'pre',
    ];

    private const array MARKS = [
        'bold' => 'strong', 'italic' => 'em', 'underline' => 'u', 'strike' => 's', 'subscript' => 'sub', 'superscript' => 'sup', 'code' => 'code',
    ];

    /** The value with HTML in place of a stored document, also of one that is the text of a block. Anything else is returned as it is. */
    public static function asHtml(mixed $content): mixed
    {
        $document = self::documentIn($content);

        if ($document !== null) {
            return self::write($document);
        }

        if (! is_array($content)) {
            return $content;
        }

        foreach ($content as $key => $value) {
            // A document under another name may be what a block means to keep.
            if ($key === 'content' || (is_array($value) && self::documentIn($value) === null)) {
                $content[$key] = self::asHtml($value);
            }
        }

        return $content;
    }

    /** @return array<array-key, mixed>|null */
    private static function documentIn(mixed $content): ?array
    {
        if (is_string($content)) {
            $content = str_starts_with(ltrim($content), '{') ? json_decode($content, true) : null;
        }

        return is_array($content)
            && ($content['type'] ?? null) === 'doc'
            && is_array($content['content'] ?? null)
            && array_is_list($content['content'])
            && array_diff(array_keys($content), ['type', 'content', 'attrs']) === []
            && array_all($content['content'], static fn (mixed $node): bool => is_array($node) && is_string($node['type'] ?? null))
                ? $content
                : null;
    }

    private static function write(mixed $node): string
    {
        if (! is_array($node)) {
            return '';
        }

        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        $attributes = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        if ($type === 'text') {
            return self::marked(e(is_string($node['text'] ?? null) ? $node['text'] : ''), $node['marks'] ?? []);
        }

        if ($type === 'hardBreak') {
            return '<br>';
        }

        if ($type === 'image') {
            $source = self::address($attributes['src'] ?? null);
            $alternative = is_string($attributes['alt'] ?? null) ? $attributes['alt'] : '';

            return $source === null ? '' : '<img src="' . e($source) . '" alt="' . e($alternative) . '">';
        }

        $inner = implode('', array_map(self::write(...), is_array($node['content'] ?? null) ? $node['content'] : []));
        $level = is_numeric($attributes['level'] ?? null) ? min(6, max(1, (int) $attributes['level'])) : 2;
        $tag = $type === 'heading' ? 'h' . $level : self::BLOCKS[$type] ?? null;

        return $tag === null ? $inner : '<' . $tag . '>' . $inner . '</' . $tag . '>';
    }

    private static function marked(string $html, mixed $marks): string
    {
        foreach (is_array($marks) ? $marks : [] as $mark) {
            $type = is_array($mark) && is_string($mark['type'] ?? null) ? $mark['type'] : '';
            $link = $type === 'link' ? self::address($mark['attrs']['href'] ?? null) : null;

            if ($link !== null) {
                $html = '<a href="' . e($link) . '">' . $html . '</a>';
            } elseif (isset(self::MARKS[$type])) {
                $html = '<' . self::MARKS[$type] . '>' . $html . '</' . self::MARKS[$type] . '>';
            }
        }

        return $html;
    }

    /** A web, mail or telephone address, or one on this site. Nothing that a browser would run. */
    private static function address(mixed $address): ?string
    {
        return is_string($address) && preg_match('~^(?:(?:https?|mailto|tel):|[/#?]|[^:\x00-\x20]*(?:[/?#]|$))[^\x00-\x1F]*$~i', $address) === 1
            ? $address
            : null;
    }
}
