<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Editor\StoredHtml;

use Override;
use Tiptap\Core\Node;

/**
 * The editor has no place for a table's caption. It is shown as the paragraph
 * above the table and becomes a caption again when the text is saved.
 */
final class TableCaption extends Node
{
    /** @var string */
    public static $name = 'tableCaption';

    /** @return list<array{tag: string}> */
    #[Override]
    public function parseHTML(): array
    {
        return [['tag' => 'caption']];
    }

    /**
     * @param  object  $node
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array<int, mixed>
     */
    public function renderHTML($node, $HTMLAttributes = []): array
    {
        return ['caption', $HTMLAttributes, 0];
    }
}
