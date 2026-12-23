<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Filament;

use Capell\Admin\Filament\Widgets\ContentFilamentWidget;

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

        // The number a block is known by is nobody's words.
        unset($value['__capell']);

        $type = $value['type'] ?? null;

        // How an empty line is aligned is not text. Any other node, such as a divider, was put there.
        if (in_array($type, self::EMPTY_NODES, true)) {
            unset($value['type'], $value['attrs']);
        }

        // Every new language starts with an empty text block. Any other block was chosen. Where a picture
        // goes in it says nothing without the picture.
        if ($type === ContentFilamentWidget::getWidgetName() && is_array($value['data'] ?? null)) {
            unset($value['type'], $value['data']['mediaAlign'], $value['data']['mediaOrdering']);
        }

        return array_any($value, self::isIn(...));
    }
}
