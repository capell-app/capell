<?php

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/tests/Support/DomQuery.php';

/**
 * What a visitor meets in a piece of public HTML, whatever elements and classes carry it.
 *
 * @return array{text: string, headings: list<string>, links: list<string>, images: list<string>, alts: list<string>, dates: list<string>}
 */
function publicOutputReading(string $html): array
{
    $tidy = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', $text));

    if (trim($html) === '') {
        return ['text' => '', 'headings' => [], 'links' => [], 'images' => [], 'alts' => [], 'dates' => []];
    }

    $page = domXPath('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    $texts = [];

    foreach (domNodes($page, '//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::svg)]') as $text) {
        if ($text instanceof DOMNode) {
            $texts[] = domText($text);
        }
    }

    $attributes = static fn (string $query, string $name): array => array_values(array_unique(array_map(
        static fn (DOMElement $element): string => domAttribute($element, $name),
        domElements($page, $query),
    )));

    $fileStore = rtrim((string) config('filesystems.disks.public.url'), '/');

    return [
        'text' => $tidy(implode(' ', $texts)),
        'headings' => array_map(
            static fn (DOMElement $heading): string => $heading->tagName . ' ' . $tidy($heading->textContent),
            domElements($page, '(//h1 | //h2 | //h3 | //h4 | //h5 | //h6)[normalize-space()]'),
        ),
        'links' => $attributes('//a[@href != ""]', 'href'),
        // The address of the file store differs from machine to machine; which file a visitor sees does not.
        'images' => array_map(
            static fn (string $source): string => str_starts_with($source, $fileStore) ? 'http://localhost/storage' . substr($source, strlen($fileStore)) : $source,
            $attributes('//img', 'src'),
        ),
        'alts' => $attributes('//img[@alt != ""]', 'alt'),
        'dates' => $attributes('//time', 'datetime'),
    ];
}
