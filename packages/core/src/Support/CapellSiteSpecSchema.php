<?php

declare(strict_types=1);

namespace Capell\Core\Support;

final class CapellSiteSpecSchema
{
    /** @return array<string, mixed> */
    public static function toArray(): array
    {
        $nullableString = ['type' => ['string', 'null']];
        $colour = ['type' => ['string', 'null'], 'pattern' => CapellSiteSpecConstraints::HEX_COLOUR_PATTERN];
        $remoteImageUrl = ['type' => ['string', 'null'], 'format' => 'uri', 'maxLength' => CapellSiteSpecConstraints::MAX_REMOTE_URL_LENGTH];

        return [
            'type' => 'object',
            'required' => ['site', 'theme', 'pages'],
            'additionalProperties' => false,
            'properties' => [
                'initialVisibility' => ['type' => 'string', 'enum' => ['private', 'public'], 'default' => 'private'],
                'acknowledgePublic' => ['type' => 'boolean', 'default' => false],
                'site' => ['type' => 'object', 'required' => ['name'], 'additionalProperties' => false, 'properties' => [
                    'name' => ['type' => 'string', 'minLength' => 1], 'businessName' => $nullableString,
                    'organisationType' => $nullableString, 'description' => $nullableString,
                ]],
                'theme' => ['type' => 'object', 'required' => ['key'], 'additionalProperties' => false, 'properties' => [
                    'key' => ['type' => 'string', 'minLength' => 1],
                    'colors' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['primary' => $colour, 'secondary' => $colour, 'accent' => $colour]],
                    'fontFamily' => $nullableString, 'linkColor' => $colour, 'linkColorActive' => $colour,
                    'container' => $nullableString, 'customCss' => $nullableString,
                    'typePairing' => $nullableString, 'preset' => $nullableString,
                ]],
                'language' => ['type' => 'object', 'additionalProperties' => false,
                    'description' => "The language is shared by every site on the install. Attributes left out never change an existing language, and a new language takes Core's own name, locale and flag for its code instead of the defaults shown here. A new language is the default only when the install has none, unless the spec states default true, which takes the default from the current language and needs --overwrite-shared on import. Default false never leaves the install without a default language.",
                    'properties' => [
                        'code' => ['type' => 'string', 'default' => 'en'], 'name' => ['type' => 'string', 'default' => 'English'],
                        'locale' => ['type' => 'string', 'default' => 'en_GB'], 'flag' => ['type' => 'string', 'default' => 'gb'],
                        'default' => ['type' => 'boolean', 'default' => true],
                    ]],
                'pages' => ['type' => 'array', 'minItems' => CapellSiteSpecConstraints::MIN_PAGES, 'maxItems' => CapellSiteSpecConstraints::MAX_PAGES, 'items' => [
                    'type' => 'object', 'required' => ['name', 'slug', 'title', 'pageType'], 'additionalProperties' => false, 'properties' => [
                        'name' => ['type' => 'string', 'minLength' => 1],
                        'slug' => ['type' => 'string', 'pattern' => CapellSiteSpecConstraints::SLUG_PATTERN],
                        'title' => ['type' => 'string', 'minLength' => 1], 'pageType' => ['type' => 'string'],
                        'url' => $nullableString, 'description' => $nullableString, 'order' => ['type' => 'integer', 'default' => 0],
                        'contentStructure' => ['type' => 'string', 'enum' => ['html', 'blocks'], 'default' => 'html'],
                        'sections' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['type', 'content'], 'additionalProperties' => false, 'properties' => [
                            'type' => ['type' => 'string'], 'content' => ['type' => 'string', 'maxLength' => CapellSiteSpecConstraints::MAX_SECTION_CONTENT_LENGTH],
                            'title' => $nullableString, 'summary' => $nullableString, 'order' => ['type' => 'integer', 'default' => 0],
                            'meta' => ['type' => 'object'],
                        ]]],
                        'blocks' => [
                            'type' => 'array',
                            'description' => 'The page body as blocks, in order, for a page with contentStructure "blocks". Each block names its type as a block provider registers it and carries that block\'s data. Text holding HTML is sanitised as section content is.',
                            'maxItems' => CapellSiteSpecConstraints::MAX_PAGE_BLOCKS,
                            'items' => ['type' => 'object', 'required' => ['type'], 'additionalProperties' => false, 'properties' => [
                                'type' => ['type' => 'string', 'pattern' => CapellSiteSpecConstraints::BLOCK_TYPE_PATTERN],
                                'data' => ['type' => 'object'],
                            ]],
                        ],
                        'visibility' => ['type' => 'object'],
                        'meta' => [
                            'type' => 'object',
                            'description' => 'Free-form page metadata. Keys listed under propertyNames have a field of their own: visibility, initialVisibility (indexing) and media.images. A slug, when given, is the slug the page is stored under.',
                            'properties' => ['slug' => ['type' => 'string', 'pattern' => CapellSiteSpecConstraints::STORED_SLUG_PATTERN]],
                            'propertyNames' => ['not' => ['enum' => CapellSiteSpecConstraints::RESERVED_PAGE_META_KEYS]],
                        ],
                        'properties' => [
                            'type' => 'object',
                            'maxProperties' => CapellSiteSpecConstraints::MAX_PAGE_PROPERTIES,
                            'additionalProperties' => [
                                'oneOf' => [
                                    ['type' => ['string', 'number', 'integer', 'boolean', 'null'], 'maxLength' => CapellSiteSpecConstraints::MAX_PROPERTY_VALUE_LENGTH],
                                    ['type' => 'object', 'required' => ['value'], 'additionalProperties' => false, 'properties' => [
                                        'value' => ['type' => ['string', 'number', 'integer', 'boolean', 'null'], 'maxLength' => CapellSiteSpecConstraints::MAX_PROPERTY_VALUE_LENGTH],
                                        'currency' => $nullableString, 'unit' => $nullableString,
                                    ]],
                                ],
                            ],
                        ],
                    ],
                ]],
                'navigations' => [
                    'type' => 'array',
                    'maxItems' => CapellSiteSpecConstraints::MAX_NAVIGATIONS,
                    'items' => [
                        'type' => 'object',
                        'required' => ['key', 'pageSlugs'],
                        'additionalProperties' => false,
                        'properties' => [
                            'key' => ['type' => 'string', 'pattern' => CapellSiteSpecConstraints::SLUG_PATTERN],
                            'name' => $nullableString,
                            'pageSlugs' => [
                                'type' => 'array',
                                'uniqueItems' => true,
                                'items' => ['type' => 'string', 'pattern' => CapellSiteSpecConstraints::SLUG_PATTERN],
                            ],
                        ],
                    ],
                ],
                'media' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'sourceUrl' => $remoteImageUrl,
                        'logo' => $remoteImageUrl,
                        'images' => [
                            'type' => 'object',
                            'maxProperties' => CapellSiteSpecConstraints::MAX_MEDIA_IMAGES,
                            'propertyNames' => ['pattern' => CapellSiteSpecConstraints::SLUG_PATTERN],
                            'additionalProperties' => ['type' => 'string', 'format' => 'uri', 'maxLength' => CapellSiteSpecConstraints::MAX_REMOTE_URL_LENGTH],
                        ],
                    ],
                ],
                'extensions' => [
                    'type' => 'array',
                    'maxItems' => CapellSiteSpecConstraints::MAX_EXTENSIONS,
                    'uniqueItems' => true,
                    'items' => ['type' => 'string', 'pattern' => CapellSiteSpecConstraints::COMPOSER_PACKAGE_PATTERN],
                ],
                'packageData' => [
                    'type' => 'object',
                    'maxProperties' => CapellSiteSpecConstraints::MAX_EXTENSIONS,
                    'propertyNames' => ['pattern' => CapellSiteSpecConstraints::SLUG_PATTERN],
                    'additionalProperties' => ['type' => 'object'],
                ],
            ],
        ];
    }
}
