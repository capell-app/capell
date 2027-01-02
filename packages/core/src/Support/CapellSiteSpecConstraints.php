<?php

declare(strict_types=1);

namespace Capell\Core\Support;

final class CapellSiteSpecConstraints
{
    public const int MIN_PAGES = 1;

    public const int MAX_PAGES = 15;

    public const int MAX_NAVIGATIONS = 5;

    public const int MAX_EXTENSIONS = 25;

    public const int MAX_MEDIA_IMAGES = 15;

    public const int MAX_MEDIA_FILE_BYTES = 5_000_000;

    public const int MAX_MEDIA_TOTAL_BYTES = 25_000_000;

    public const int MAX_REMOTE_URL_LENGTH = 2048;

    public const string SLUG_PATTERN = '^[a-z0-9]+(?:-[a-z0-9]+)*$';

    /** A slug a page is stored under: a spec slug, or `/` for the home page the installer created. */
    public const string STORED_SLUG_PATTERN = '^(?:\/|[a-z0-9]+(?:-[a-z0-9]+)*)$';

    public const string HEX_COLOUR_PATTERN = '^#[0-9A-Fa-f]{6}$';

    public const string COMPOSER_PACKAGE_PATTERN = '^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?\/[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$';

    public const int MAX_SECTION_CONTENT_LENGTH = 20000;

    /** Typed property values one page may set; each must match a property attached to its page type. */
    public const int MAX_PAGE_PROPERTIES = 50;

    public const int MAX_PAGE_BLOCKS = 100;

    /** A block type as block providers register it, such as `hero` or `call-to-action`. */
    public const string BLOCK_TYPE_PATTERN = '^[a-z0-9]+(?:[-_.][a-z0-9]+)*$';

    /** Characters in one text property value; property rules can set a tighter limit. */
    public const int MAX_PROPERTY_VALUE_LENGTH = 5000;

    /**
     * Page `meta` keys the importer or the page creator treats as authoritative. Each has a validated
     * field of its own, so a spec may not set it through the free-form `meta` object. `slug` is not
     * listed: a page may store itself under a different slug than the one other parts of the spec use
     * to refer to it, so `meta.slug` stays, but it must match {@see self::STORED_SLUG_PATTERN}.
     *
     * @var list<string>
     */
    public const array RESERVED_PAGE_META_KEYS = ['robots', 'noindex', 'visibility', 'image_id', 'image_media_id'];

    public const int MAX_TOTAL_CONTENT_LENGTH = 200000;

    public static function validationRegex(string $pattern): string
    {
        return sprintf('regex:/%s/', $pattern);
    }
}
