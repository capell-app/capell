<?php

declare(strict_types=1);

namespace Capell\Core\Support\SiteSpec;

use Capell\Core\Actions\SanitizeSiteSpecSectionHtmlAction;
use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Data\SiteSpec\CapellSiteSpecPageData;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Models\Page;
use Capell\Core\Support\CapellSiteSpecConstraints;
use Capell\Core\Support\Json\JsonCodec;

/** Turns a SiteSpec page's sections, or its blocks, into the body stored on the page. */
final class SiteSpecPageContent
{
    /**
     * The body an import stores: the page's blocks for a `blocks` page, otherwise
     * its sections as HTML.
     *
     * @return string|list<array<string, mixed>>
     */
    public static function body(CapellSiteSpecPageData $page): string|array
    {
        return $page->isBlocks() ? self::sanitisedBlocks($page->blocks) : self::html($page);
    }

    /**
     * Blocks as an import stores them. Every text value that holds markup is
     * sanitised as section HTML is, at any depth; everything else is kept as written.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function sanitisedBlocks(array $blocks): array
    {
        $sanitised = [];

        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }

            if (! is_string($block['type'] ?? null)) {
                continue;
            }

            // A block written without data keeps no data key, so it compares equal to itself.
            $sanitised[] = array_key_exists('data', $block) && is_array($block['data'])
                ? ['type' => $block['type'], 'data' => self::sanitiseValues($block['data'])]
                : ['type' => $block['type']];
        }

        return $sanitised;
    }

    /**
     * Points the page at the content structure the spec's body is in before that body
     * is written, so a blocks body is not stored on a page that reads HTML (or the
     * reverse). The override is cleared when the page type's default already matches.
     */
    public static function matchContentStructure(Page $page, CapellSiteSpecPageData $spec): void
    {
        $current = $page->getAttributeFromArray('content_structure_override');

        // An HTML body on a page with no override is the common case and needs nothing.
        if (! $spec->isBlocks() && $current === null) {
            return;
        }

        $page->loadMissing('blueprint');
        $wanted = $spec->isBlocks() ? ContentStructure::Blocks : ContentStructure::Html;
        $default = $page->blueprint->content_structure ?? ContentStructure::Html;
        $override = $wanted === $default ? null : $wanted->value;

        if ($current !== $override) {
            $page->update(['content_structure_override' => $override]);
        }

        // A translation that already loaded its page would otherwise read the body with the old structure.
        foreach ($page->relationLoaded('translations') ? $page->translations : [] as $translation) {
            $translation->setRelation('translatable', $page);
        }
    }

    /**
     * Whether a stored body is a list of blocks a SiteSpec can carry: each item has
     * a block type and, when present, an array of data.
     */
    public static function isBlockList(mixed $content): bool
    {
        if (! is_array($content) || ! array_is_list($content)) {
            return false;
        }

        return array_all($content, self::isBlock(...));
    }

    /**
     * A body in a form two bodies can be compared by: HTML as an import would store
     * it, and blocks as JSON with object keys sorted, since a spec file sorts them.
     */
    public static function comparable(mixed $content): string
    {
        if (is_string($content) || $content === null) {
            return self::sanitisedBody((string) $content);
        }

        // A stored block body compares as an import would store it, as an HTML body does.
        $blocks = self::isBlockList($content) ? self::sanitisedBlocks((array) $content) : (array) $content;

        return JsonCodec::encode(SiteSpecJson::sortKeys($blocks));
    }

    /** A `javascript:`, `vbscript:` or non-image `data:` address, which a page must never link to. */
    public static function isScriptUrl(string $value): bool
    {
        $normalised = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $value));

        return str_starts_with($normalised, 'javascript:')
            || str_starts_with($normalised, 'vbscript:')
            || (str_starts_with($normalised, 'data:') && ! str_starts_with($normalised, 'data:image/'));
    }

    public static function html(CapellSiteSpecPageData $page): string
    {
        return collect($page->sections)->sortBy('order')->map(static function ($section): string {
            $heading = filled($section->title) ? '<h2>' . e($section->title) . '</h2>' : '';

            return $heading . SanitizeSiteSpecSectionHtmlAction::run($section->content);
        })->implode('');
    }

    /**
     * A stored page body as an import would write it. A body too long to sanitise is
     * returned as it is, so it still compares as different from any spec.
     */
    public static function sanitisedBody(string $html): string
    {
        return mb_strlen($html) > CapellSiteSpecConstraints::MAX_SECTION_CONTENT_LENGTH ? $html : SanitizeSiteSpecSectionHtmlAction::run($html);
    }

    /** One block as a SiteSpec carries it: a valid type and, when present, an array of data, and nothing else. */
    private static function isBlock(mixed $block): bool
    {
        return is_array($block)
            && is_string($block['type'] ?? null)
            && preg_match('/' . CapellSiteSpecConstraints::BLOCK_TYPE_PATTERN . '/', $block['type']) === 1
            && (! array_key_exists('data', $block) || is_array($block['data']))
            && array_diff(array_keys($block), ['type', 'data']) === [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function sanitiseValues(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::sanitiseValues($value);
            } elseif (is_string($value) && self::isScriptUrl($value)) {
                // A block may print a value as a link; a script address is never kept.
                $values[$key] = '';
            } elseif (is_string($value) && preg_match('/<[a-z!\/?]/i', $value) === 1) {
                // Only text that holds tags is sanitised, so plain text such as "a < b" is kept as written.
                // Sanitised whatever its length: unlike a page body, an over-long block value is never kept as written.
                $values[$key] = resolve(SanitizesPublicHtml::class)->sanitize($value, HtmlSanitizerProfile::RichText);
            }
        }

        return $values;
    }
}
