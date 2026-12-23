<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Filament;

/** Tells a form's empty fields, including an empty text editor or content block, from ones somebody filled in. */
final class WrittenContent
{
    /** The parts of an empty text editor's document. */
    private const array EMPTY_NODES = ['doc', 'paragraph', 'heading', 'bulletList', 'orderedList', 'listItem', 'blockquote', 'hardBreak'];

    public static function isIn(mixed $value): bool
    {
        if (is_string($value)) {
            return preg_replace('~</?(?:p|br|div|span|h[1-6])\b[^>]*>|&nbsp;|[\s\x{A0}]~iu', '', $value) !== '';
        }

        if (! is_array($value)) {
            return $value !== null && $value !== false;
        }

        $type = $value['type'] ?? null;
        unset($value['type']);

        // How an empty line is aligned is not text.
        if (in_array($type, self::EMPTY_NODES, true)) {
            unset($value['attrs']);
        }

        return array_any($value, self::isIn(...));
    }
}
