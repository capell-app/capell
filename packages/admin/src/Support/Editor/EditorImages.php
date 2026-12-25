<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Editor;

use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlDocument;
use Closure;

/**
 * Finds the images in editor text, whether an editor holds it as a document or
 * as HTML, at any depth of a form's state.
 */
final class EditorImages
{
    /**
     * Gives each image with an id a new id and address, or leaves it when $replace returns null.
     *
     * @param  Closure(string $id, ?string $address, ?string $alt): (array{id: string, src: string|null}|null)  $replace
     */
    public static function replace(mixed $state, Closure $replace): mixed
    {
        if (is_string($state)) {
            return stripos($state, '<img') === false ? $state : self::replaceInHtml($state, $replace);
        }

        if (! is_array($state)) {
            return $state;
        }

        $id = ($state['type'] ?? null) === 'image' ? ($state['attrs']['id'] ?? null) : null;

        if (is_string($id) && $id !== '') {
            $new = $replace($id, self::text($state['attrs']['src'] ?? null), self::text($state['attrs']['alt'] ?? null));

            if ($new !== null) {
                $state['attrs'] = [...$state['attrs'], ...$new];
            }

            return $state;
        }

        foreach ($state as $key => $value) {
            // The stored text a document keeps beside it is a copy. Its images are the document's own.
            $state[$key] = $key === StoredHtmlDocument::STORED ? $value : self::replace($value, $replace);
        }

        return $state;
    }

    private static function replaceInHtml(string $html, Closure $replace): string
    {
        return preg_replace_callback(
            '/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i',
            static function (array $match) use ($replace): string {
                $id = self::attribute($match[0], 'data-id');

                if ($id === null || $id === '') {
                    return $match[0];
                }

                $new = $replace($id, self::attribute($match[0], 'src'), self::attribute($match[0], 'alt'));

                if ($new === null) {
                    return $match[0];
                }

                return self::withAttributes($match[0], [
                    'data-id' => $new['id'],
                    'src' => $new['src'],
                    'data-mce-src' => self::attribute($match[0], 'data-mce-src') === null ? null : $new['src'],
                ]);
            },
            $html,
        ) ?? $html;
    }

    private static function attribute(string $tag, string $name): ?string
    {
        return preg_match(self::attributePattern($name), $tag, $match) === 1
            ? html_entity_decode(substr($match[1], 1, -1), ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : null;
    }

    /** @param  array<string, string|null>  $attributes */
    private static function withAttributes(string $tag, array $attributes): string
    {
        foreach ($attributes as $name => $value) {
            $tag = preg_replace(self::attributePattern($name), '', $tag) ?? $tag;

            if ($value !== null) {
                $tag = '<img ' . $name . '="' . e($value) . '"' . substr($tag, 4);
            }
        }

        return $tag;
    }

    private static function attributePattern(string $name): string
    {
        return '/\s' . preg_quote($name, '/') . '\s*=\s*("[^"]*"|\'[^\']*\')/i';
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
