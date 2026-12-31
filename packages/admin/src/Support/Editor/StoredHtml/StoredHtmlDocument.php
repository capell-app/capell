<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Editor\StoredHtml;

use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Tiptap\Core\Mark;
use Tiptap\Core\Node;

/**
 * Stored HTML may say `<td>£4.20</td>`, where the editor needs a paragraph in
 * the cell. Without one the browser loses the caret, and what a person types
 * lands in another block. `fit()` adds what the editor's rules ask for and
 * notes on each addition where it stands; `loosen()` takes the noted ones out
 * again, so visitors keep the markup that was stored.
 *
 * @phpstan-type EditorNode array<string, mixed>
 */
final class StoredHtmlDocument
{
    /** Holds stored HTML that the editor cannot write back in full. */
    public const string STORED = 'stored';

    /** Names the kind of block an added node stands in. */
    private const string BARE_IN = 'bareIn';

    private const array INLINE = ['text', 'image', 'hardBreak', 'mention', 'mergeTag'];

    private const array NEEDS_BLOCKS = ['doc', 'blockquote', 'tableCell', 'tableHeader', 'listItem', 'gridColumn', 'detailsContent', 'lead'];

    private const array LISTS = ['bulletList', 'orderedList'];

    /** What the browser writes on every such block. Text that lacks it would count as edited once it comes back. */
    private const array DEFAULTS = [
        'tableCell' => ['colspan' => 1, 'rowspan' => 1],
        'tableHeader' => ['colspan' => 1, 'rowspan' => 1],
        'orderedList' => ['start' => 1],
        'paragraph' => ['textAlign' => 'start'],
    ];

    /**
     * @param  EditorNode  $document
     * @return EditorNode
     */
    public static function fit(array $document): array
    {
        return self::fitNode($document)[0] ?? $document;
    }

    /**
     * @param  EditorNode  $document
     * @return EditorNode
     */
    public static function loosen(array $document, bool $keepsDefaults = false): array
    {
        return self::loosenNode($document, $keepsDefaults);
    }

    /**
     * Keeps the stored HTML beside the text when the editor would write it back
     * differently. It is signed: a browser must not be able to put its own there.
     *
     * @param  EditorNode  $document
     * @return EditorNode
     */
    public static function remember(array $document, string $stored, string $written): array
    {
        if ($stored === $written || trim($stored) === '') {
            return $document;
        }

        $nodes = self::children($document);
        $nodes[0] ??= self::added('paragraph', 'doc');
        $nodes[0]['attrs'] = [...self::attributes($nodes[0]), self::STORED => [
            'html' => $stored,
            'signature' => self::signature($stored, $written),
        ]];

        return [...$document, 'content' => $nodes];
    }

    /**
     * The stored HTML, when the document still says what it said on loading.
     *
     * @param  EditorNode  $document
     */
    public static function recall(array $document, string $written): ?string
    {
        $stored = self::attributes(self::children($document)[0] ?? [])[self::STORED] ?? null;

        if (! is_array($stored) || ! is_string($stored['html'] ?? null) || ! is_string($stored['signature'] ?? null)) {
            return null;
        }

        return hash_equals(self::signature($stored['html'], $written), $stored['signature']) ? $stored['html'] : null;
    }

    /**
     * The notes that a form's state holds, wherever they stand in it, each named by its signature.
     *
     * @param  array<array-key, mixed>  $state
     * @return list<string>
     */
    public static function notesIn(array $state): array
    {
        $notes = [];

        array_walk_recursive($state, static function (mixed $value, int|string $key) use (&$notes): void {
            if ($key === 'signature' && is_string($value)) {
                $notes[] = $value;
            }
        });

        return $notes;
    }

    /**
     * The document without its note, unless the note is one of those named. Text that came back as plain text
     * and not as a document was not loaded from the store, so the editor writes it.
     *
     * @param  EditorNode  $document
     * @param  list<string>  $notes
     * @return EditorNode
     */
    public static function withOnlyNotes(array $document, array $notes): array
    {
        $note = self::attributes(self::children($document)[0] ?? [])[self::STORED] ?? null;

        if (! is_array($note) || in_array($note['signature'] ?? null, $notes, true)) {
            return $document;
        }

        return self::typed($document);
    }

    /**
     * The document as the editor would have made it from typed text: nothing in it says that it was read from
     * stored text, so every paragraph that was added for the editor stays when it is saved.
     *
     * @param  EditorNode  $node
     * @return EditorNode
     */
    public static function typed(array $node): array
    {
        $attributes = array_diff_key(self::attributes($node), [self::STORED => true, self::BARE_IN => true]);

        $node = self::withAttributes($node, $attributes);

        return array_key_exists('content', $node) ? [...$node, 'content' => array_map(self::typed(...), self::children($node))] : $node;
    }

    /**
     * For an editor's document read outside its form, such as a kept draft.
     *
     * @param  EditorNode  $document
     */
    public static function toHtml(array $document): string
    {
        $loosened = self::loosen($document);
        $renderer = RichContentRenderer::make($loosened)->plugins([new StoredHtmlPlugin]);
        $written = self::placeCaptions($renderer->getEditor()->getHTML());

        return self::recall($document, $written) ?? self::placeCaptions($renderer->toHtml());
    }

    /**
     * The document that a stored text is, when it can be nothing else: text a person typed is always stored
     * inside HTML, so only an editor's state that was stored unwritten reads as `{"type":"doc","content":[…]}`.
     *
     * @return EditorNode|null
     */
    public static function fromStored(mixed $stored): ?array
    {
        if (is_string($stored)) {
            $stored = str_starts_with(ltrim($stored), '{') ? json_decode($stored, true) : null;
        }

        $isDocument = is_array($stored)
            && ($stored['type'] ?? null) === 'doc'
            && is_array($stored['content'] ?? null)
            && array_is_list($stored['content'])
            && array_diff(array_keys($stored), ['type', 'content', 'attrs']) === []
            && array_all($stored['content'], static fn (mixed $node): bool => is_array($node) && is_string($node['type'] ?? null));

        return $isDocument ? $stored : null;
    }

    /**
     * What Save stores for this document: the stored HTML it remembers, or else what the editor writes.
     * Unlike `toHtml()`, blocks of a package stay blocks and pictures keep their address. Null when the
     * editor here does not know every kind of block and mark in it, as without the plugin that wrote them.
     *
     * @param  EditorNode  $document
     */
    public static function toStoredHtml(array $document): ?string
    {
        $editor = RichContentRenderer::make(self::loosen($document))->plugins([new StoredHtmlPlugin])->getEditor();
        $written = self::placeCaptions($editor->getHTML());
        $recalled = self::recall($document, $written);

        if ($recalled !== null) {
            return $recalled;
        }

        $known = array_map(static fn (Node|Mark $extension): string => $extension::$name, [...$editor->schema->nodes, ...$editor->schema->marks]);

        return array_diff(self::typesIn($document), $known) === [] ? $written : null;
    }

    /** The PHP editor writes everything in a table inside its body, where a caption may not stand. */
    public static function placeCaptions(string $html): string
    {
        return preg_replace('~<tbody>(<caption>.*?</caption>)~s', '$1<tbody>', $html) ?? $html;
    }

    /**
     * The kinds of nodes and marks a document holds.
     *
     * @param  EditorNode  $node
     * @return list<string>
     */
    private static function typesIn(array $node): array
    {
        $types = [(string) ($node['type'] ?? '')];

        foreach ([...self::children($node), ...(array) ($node['marks'] ?? [])] as $child) {
            $types = [...$types, ...(is_array($child) ? self::typesIn($child) : [])];
        }

        return $types;
    }

    /**
     * @param  EditorNode  $node
     * @return list<EditorNode> More than one when something has to stand outside the node.
     */
    private static function fitNode(array $node): array
    {
        $type = $node['type'] ?? null;

        if (! is_string($type) || in_array($type, self::INLINE, true)) {
            return [$node];
        }

        if (isset(self::DEFAULTS[$type])) {
            $node['attrs'] = [...self::DEFAULTS[$type], ...self::attributes($node)];
        }

        if ($type === 'table') {
            return self::fitTable($node);
        }

        if (in_array($type, ['paragraph', 'heading', 'detailsSummary'], true)) {
            return [self::withChildren($node, self::inlineNodes(self::children($node)))];
        }

        $children = [];

        foreach (self::children($node) as $child) {
            $children = [...$children, ...self::fitNode($child)];
        }

        if ($type === LooseBlock::$name) {
            return [[...$node, 'content' => $children]];
        }

        if ($type === 'details') {
            return [[...$node, 'content' => self::fitDetails($children)]];
        }

        if (in_array($type, self::LISTS, true)) {
            return [[...$node, 'content' => self::fitList($children, $type)]];
        }

        if (in_array($type, self::NEEDS_BLOCKS, true)) {
            return [[...$node, 'content' => self::fitBlocks($children, $type)]];
        }

        // Code, a row or a block of a package: the browser knows no loose block there either.
        return [self::withChildren($node, self::withoutLooseBlocks($children))];
    }

    /**
     * @param  list<EditorNode>  $children
     * @return list<EditorNode>
     */
    private static function fitBlocks(array $children, string $parent): array
    {
        $blocks = [];
        $line = [];
        $endLine = static function () use (&$blocks, &$line, $parent): void {
            if (array_any($line, static fn (array $node): bool => $node['type'] !== 'text' || trim((string) ($node['text'] ?? ''), " \t\r\n") !== '')) {
                $blocks[] = self::added('paragraph', $parent, $line);
            }

            $line = [];
        };

        foreach ($children as $child) {
            if (in_array($child['type'] ?? null, self::INLINE, true)) {
                $line[] = $child;

                continue;
            }

            $endLine();
            // A caption that stands outside a table is opened up like any other loose block.
            $isLoose = in_array($child['type'] ?? null, [LooseBlock::$name, TableCaption::$name], true);
            $blocks = [...$blocks, ...($isLoose ? self::fitBlocks(self::children($child), $parent) : [$child])];
        }

        $endLine();

        // A cleared text is an empty document, and stays one.
        $needsParagraph = $parent === 'listItem' ? ($blocks[0]['type'] ?? null) !== 'paragraph' : $blocks === [] && $parent !== 'doc';

        return $needsParagraph ? [self::added('paragraph', $parent), ...$blocks] : $blocks;
    }

    /**
     * @param  list<EditorNode>  $children
     * @return list<EditorNode>
     */
    private static function fitList(array $children, string $list): array
    {
        $items = [];

        foreach (self::withoutLooseBlocks($children) as $child) {
            if (($child['type'] ?? null) === 'listItem') {
                $items[] = $child;
            } elseif (($blocks = self::fitBlocks([$child], 'listItem')) !== [] && ! self::isBlankText($child)) {
                $items[] = self::added('listItem', $list, $blocks);
            }
        }

        return $items === [] ? [self::added('listItem', $list, self::fitBlocks([], 'listItem'))] : $items;
    }

    /**
     * @param  list<EditorNode>  $children
     * @return list<EditorNode>
     */
    private static function fitDetails(array $children): array
    {
        $summary = null;
        $content = null;
        $loose = [];

        foreach ($children as $child) {
            match (true) {
                ($child['type'] ?? null) === 'detailsSummary' && $summary === null => $summary = $child,
                ($child['type'] ?? null) === 'detailsContent' && $content === null => $content = $child,
                default => $loose[] = $child,
            };
        }

        $loose = self::fitBlocks($loose, 'detailsContent');

        if ($content === null) {
            $content = self::added('detailsContent', 'details', $loose);
        } elseif (array_any($loose, static fn (array $node): bool => self::children($node) !== [])) {
            $content['content'] = [...self::children($content), ...$loose];
        }

        return [$summary ?? self::added('detailsSummary', 'details'), $content];
    }

    /**
     * @param  EditorNode  $table
     * @return list<EditorNode>
     */
    private static function fitTable(array $table): array
    {
        $above = [];
        $rows = [];

        foreach (self::withoutLooseBlocks(self::children($table)) as $child) {
            if (($child['type'] ?? null) === 'tableRow') {
                $rows[] = self::withChildren($child, self::withoutLooseBlocks(array_merge(...array_map(self::fitNode(...), self::children($child)))));
            } elseif (($child['type'] ?? null) === TableCaption::$name) {
                $above[] = self::added('paragraph', 'table', self::inlineNodes(self::children($child)));
            } elseif (! self::isBlankText($child)) {
                // Browsers show anything else that is loose in a table above it too.
                $above = [...$above, ...self::fitNode($child)];
            }
        }

        return $rows === [] ? $above : [...$above, [...$table, 'content' => $rows]];
    }

    /**
     * @param  EditorNode  $node
     * @return EditorNode
     */
    private static function loosenNode(array $node, bool $keepsDefaults): array
    {
        $type = $node['type'] ?? null;
        $children = array_map(static fn (array $child): array => self::loosenNode($child, $keepsDefaults), self::children($node));
        $loosened = [];

        foreach ($children as $index => $child) {
            $previous = $children[$index - 1] ?? [];
            $next = $children[$index + 1] ?? [];

            if (self::isCaptionOf($child, $next)) {
                continue;
            }

            if (($child['type'] ?? null) === 'table' && self::isCaptionOf($previous, $child)) {
                $child['content'] = [
                    ['type' => TableCaption::$name, 'content' => self::children($previous)],
                    ...self::children($child),
                ];
            }

            // Two of them side by side are two paragraphs: a person pressed Enter.
            $standsAlone = ! self::isAdded($previous, $type) && ! self::isAdded($next, $type);

            $loosened = match (true) {
                ! self::isAdded($child, $type) => [...$loosened, $child],
                $child['type'] === 'paragraph' => [...$loosened, ...($standsAlone ? self::children($child) : [$child])],
                $child['type'] === 'detailsContent' => [...$loosened, ...self::children($child)],
                $child['type'] === 'detailsSummary' => [...$loosened, ...(self::children($child) === [] ? [] : [$child])],
                // Words typed in an item that only held a list make it a real item.
                default => [...$loosened, ...(array_any(self::children($child), static fn (array $inner): bool => in_array($inner['type'] ?? null, self::INLINE, true)) ? [$child] : self::children($child))],
            };
        }

        return self::withoutNotes(self::withChildren($node, $loosened), $keepsDefaults);
    }

    /**
     * In place, so that a stored document keeps the order it had.
     *
     * @param  EditorNode  $node
     * @param  array<string, mixed>  $attributes
     * @return EditorNode
     */
    private static function withAttributes(array $node, array $attributes): array
    {
        $node['attrs'] = $attributes;

        if ($attributes === []) {
            unset($node['attrs']);
        }

        return $node;
    }

    /**
     * @param  EditorNode  $node
     * @return EditorNode
     */
    private static function withoutNotes(array $node, bool $keepsDefaults): array
    {
        // The parent still has to read where this node was added; nothing else needs these.
        $attributes = array_diff_key(self::attributes($node), [self::STORED => true]);

        foreach ($keepsDefaults ? [] : self::DEFAULTS[$node['type'] ?? ''] ?? [] as $name => $default) {
            if (in_array($attributes[$name] ?? null, [$default, (string) $default], true)) {
                unset($attributes[$name]);
            }
        }

        return self::withAttributes($node, $attributes);
    }

    /** @param  EditorNode  $node */
    private static function isAdded(array $node, mixed $parent): bool
    {
        $attributes = self::attributes($node);

        return is_string($parent)
            && ($attributes[self::BARE_IN] ?? null) === $parent
            // A paragraph a person has aligned has to stay one.
            && in_array($attributes['textAlign'] ?? null, [null, 'start'], true);
    }

    /**
     * @param  EditorNode  $node
     * @param  EditorNode  $next
     */
    private static function isCaptionOf(array $node, array $next): bool
    {
        return ($next['type'] ?? null) === 'table' && ($node['type'] ?? null) === 'paragraph' && self::isAdded($node, 'table');
    }

    /**
     * @param  list<EditorNode>  $content
     * @return EditorNode
     */
    private static function added(string $type, string $parent, array $content = []): array
    {
        return ['type' => $type, 'attrs' => [...self::DEFAULTS[$type] ?? [], self::BARE_IN => $parent], 'content' => $content];
    }

    /**
     * @param  list<EditorNode>  $nodes
     * @return list<EditorNode>
     */
    private static function inlineNodes(array $nodes): array
    {
        $inline = [];

        foreach ($nodes as $node) {
            // Only text the editor has no other place for is opened up; a block of a package is left as it is.
            $opened = in_array($node['type'] ?? null, ['paragraph', 'heading', LooseBlock::$name], true);
            $inline = [...$inline, ...($opened ? self::inlineNodes(self::children($node)) : [$node])];
        }

        return $inline;
    }

    /**
     * @param  list<EditorNode>  $nodes
     * @return list<EditorNode>
     */
    private static function withoutLooseBlocks(array $nodes): array
    {
        $opened = [];

        foreach ($nodes as $node) {
            $opened = [...$opened, ...(($node['type'] ?? null) === LooseBlock::$name ? self::withoutLooseBlocks(self::children($node)) : [$node])];
        }

        return $opened;
    }

    /** @param  EditorNode  $node */
    private static function isBlankText(array $node): bool
    {
        return ($node['type'] ?? null) === 'text' && trim((string) ($node['text'] ?? ''), " \t\r\n") === '';
    }

    /**
     * @param  EditorNode  $node
     * @param  list<EditorNode>  $children
     * @return EditorNode
     */
    private static function withChildren(array $node, array $children): array
    {
        // A node that never had a list of children, such as a line, does not get one.
        return $children === [] && ! array_key_exists('content', $node) ? $node : [...$node, 'content' => $children];
    }

    /**
     * @param  EditorNode  $node
     * @return list<EditorNode>
     */
    private static function children(array $node): array
    {
        return is_array($node['content'] ?? null) ? array_values(array_filter($node['content'], is_array(...))) : [];
    }

    /**
     * @param  EditorNode  $node
     * @return array<string, mixed>
     */
    private static function attributes(array $node): array
    {
        return is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
    }

    private static function signature(string $stored, string $written): string
    {
        return hash_hmac('sha256', hash('sha256', $written) . $stored, (string) config('app.key'));
    }
}
