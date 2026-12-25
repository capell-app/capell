<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Editor\StoredHtml;

use Override;
use Tiptap\Core\Node;

/**
 * Marks where a tag the editor has no block for begins and ends, so the words
 * of two of them are not run together. It only lives while stored HTML is
 * read: {@see StoredHtmlDocument::fit()} takes every one of them out again.
 */
final class LooseBlock extends Node
{
    private const array TAGS = [
        'address', 'article', 'aside', 'dd', 'div', 'dl', 'dt', 'figcaption', 'figure', 'footer', 'header', 'main', 'nav', 'section',
    ];

    /** @var string */
    public static $name = 'looseBlock';

    /** @return list<array{tag: string, priority: int}> */
    #[Override]
    public function parseHTML(): array
    {
        // Every other rule for the same tag, such as the one for columns, goes first.
        return array_map(static fn (string $tag): array => ['tag' => $tag, 'priority' => 1], self::TAGS);
    }
}
