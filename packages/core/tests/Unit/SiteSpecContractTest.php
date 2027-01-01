<?php

declare(strict_types=1);

use Capell\Core\Actions\SanitizeSiteSpecSectionHtmlAction;
use Capell\Core\Actions\ValidateSiteSpecAction;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Support\CapellSiteSpecConstraints;
use Capell\Core\Support\CapellSiteSpecSchema;

function validSiteSpecPayload(): array
{
    return [
        'site' => ['name' => 'Harbour Books'],
        'theme' => ['key' => 'default', 'colors' => ['primary' => '#123456']],
        'pages' => [[
            'name' => 'Home',
            'slug' => 'home',
            'title' => 'Welcome',
            'pageType' => 'page',
            'sections' => [['type' => 'content', 'content' => '<p>Hello</p>']],
        ]],
    ];
}

it('normalizes the neutral site spec contract', function (): void {
    $spec = CapellSiteSpecData::validateAndCreate(validSiteSpecPayload());

    expect($spec->language->locale)->toBe('en_GB')
        ->and($spec->pages[0]->resolvedUrl())->toBe('/home')
        ->and($spec->theme->colors->primary)->toBe('#123456')
        ->and($spec->navigations)->toBe([])
        ->and($spec->media->hasRemoteAssets())->toBeFalse()
        ->and($spec->extensions)->toBe([]);
});

it('normalizes deterministic navigation media and extension inputs', function (): void {
    $payload = validSiteSpecPayload();
    $payload['navigations'] = [[
        'key' => 'main',
        'name' => 'Main navigation',
        'pageSlugs' => ['home'],
    ]];
    $payload['media'] = [
        'sourceUrl' => 'https://example.com',
        'logo' => 'https://example.com/logo.png',
        'images' => ['home' => 'https://example.com/home.png'],
    ];
    $payload['extensions'] = ['capell-app/navigation'];
    $payload['packageData'] = ['access-gate' => ['site' => ['enabled' => true]]];

    $spec = CapellSiteSpecData::validateAndCreate($payload);

    expect($spec->navigations[0]->key)->toBe('main')
        ->and($spec->navigations[0]->pageSlugs)->toBe(['home'])
        ->and($spec->media->logo)->toBe('https://example.com/logo.png')
        ->and($spec->media->images)->toBe(['home' => 'https://example.com/home.png'])
        ->and($spec->extensions)->toBe(['capell-app/navigation'])
        ->and($spec->packageData)->toBe(['access-gate' => ['site' => ['enabled' => true]]]);
});

it('publishes a bounded schema matching the contract', function (): void {
    $schema = CapellSiteSpecSchema::toArray();

    expect($schema['properties']['pages']['minItems'])->toBe(CapellSiteSpecConstraints::MIN_PAGES)
        ->and($schema['properties']['pages']['maxItems'])->toBe(CapellSiteSpecConstraints::MAX_PAGES)
        ->and($schema['properties']['pages']['items']['properties']['slug']['pattern'])->toBe(CapellSiteSpecConstraints::SLUG_PATTERN)
        ->and($schema['properties']['theme']['properties']['colors']['properties']['primary']['pattern'])->toBe(CapellSiteSpecConstraints::HEX_COLOUR_PATTERN)
        ->and($schema['properties']['pages']['items']['properties']['sections']['items']['properties']['content']['maxLength'])
        ->toBe(CapellSiteSpecConstraints::MAX_SECTION_CONTENT_LENGTH)
        ->and($schema['properties']['navigations']['maxItems'])->toBe(CapellSiteSpecConstraints::MAX_NAVIGATIONS)
        ->and($schema['properties']['media']['properties']['images']['maxProperties'])->toBe(CapellSiteSpecConstraints::MAX_MEDIA_IMAGES)
        ->and($schema['properties']['extensions']['maxItems'])->toBe(CapellSiteSpecConstraints::MAX_EXTENSIONS)
        ->and($schema['properties']['packageData']['maxProperties'])->toBe(CapellSiteSpecConstraints::MAX_EXTENSIONS);
});

it('sanitizes unsafe section html and rejects oversized input', function (): void {
    expect(SanitizeSiteSpecSectionHtmlAction::run('<p class="lead">Safe</p><script>alert(1)</script>'))
        ->toBe('<p class="lead">Safe</p>');

    SanitizeSiteSpecSectionHtmlAction::run(str_repeat('a', 20001));
})->throws(InvalidArgumentException::class);

it('validates catalogue keys slugs colours and content limits', function (): void {
    $valid = ValidateSiteSpecAction::run(validSiteSpecPayload(), ['default'], ['page'], ['content']);

    $invalidPayload = validSiteSpecPayload();
    $invalidPayload['theme']['key'] = 'missing';
    $invalidPayload['theme']['colors']['primary'] = 'red';
    $invalidPayload['pages'][] = array_merge($invalidPayload['pages'][0], ['slug' => 'home']);
    $invalidPayload['pages'][0]['sections'][0]['type'] = 'unknown';
    $invalid = ValidateSiteSpecAction::run($invalidPayload, ['default'], ['page'], ['content']);

    expect($valid['valid'])->toBeTrue()
        ->and($valid['normalized'])->not->toBeNull()
        ->and($invalid['valid'])->toBeFalse()
        ->and($invalid['errors'])->toHaveKeys(['theme.key', 'theme.colors.primary', 'pages.1.slug', 'pages.0.sections.0.type']);
});

it('enforces the page and total content limits', function (): void {
    $payload = validSiteSpecPayload();
    $payload['pages'] = array_fill(0, 16, $payload['pages'][0]);
    $payload['pages'][0]['sections'][0]['content'] = str_repeat('x', 20001);

    $result = ValidateSiteSpecAction::run($payload, ['default'], ['page'], ['content']);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKeys(['pages', 'pages.0.sections.0.content']);
});

it('caps the length of a text property value, given bare or as a value object', function (): void {
    $payload = validSiteSpecPayload();
    $payload['pages'][0]['properties'] = [
        'summary' => str_repeat('x', CapellSiteSpecConstraints::MAX_PROPERTY_VALUE_LENGTH + 1),
        'code' => ['value' => str_repeat('x', CapellSiteSpecConstraints::MAX_PROPERTY_VALUE_LENGTH + 1)],
        'note' => str_repeat('x', CapellSiteSpecConstraints::MAX_PROPERTY_VALUE_LENGTH),
        'count' => 123456789,
    ];

    $result = ValidateSiteSpecAction::run($payload, ['default'], ['page'], ['content']);

    expect($result['valid'])->toBeFalse()
        ->and(array_keys($result['errors']))->toBe(['pages.0.properties.summary', 'pages.0.properties.code.value'])
        ->and($result['errors']['pages.0.properties.summary'][0])->toContain((string) CapellSiteSpecConstraints::MAX_PROPERTY_VALUE_LENGTH)
        ->and(CapellSiteSpecSchema::toArray()['properties']['pages']['items']['properties']['properties']['additionalProperties']['oneOf'][0]['maxLength'])
        ->toBe(CapellSiteSpecConstraints::MAX_PROPERTY_VALUE_LENGTH);
});

it('rejects invalid or oversized package-owned SiteSpec data', function (): void {
    $payload = validSiteSpecPayload();
    $payload['packageData'] = ['Invalid Key' => ['value' => str_repeat('x', 200001)]];

    $result = ValidateSiteSpecAction::run($payload, ['default'], ['page'], ['content']);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKeys(['packageData', 'packageData.Invalid Key']);
});

it('rejects excessive aggregate section content', function (): void {
    $payload = validSiteSpecPayload();
    $payload['pages'][0]['sections'] = array_fill(0, 11, [
        'type' => 'content',
        'content' => str_repeat('x', 20000),
    ]);

    $result = ValidateSiteSpecAction::run($payload, ['default'], ['page'], ['content']);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKey('pages');
});

it('requires explicit acknowledgement for public visibility', function (): void {
    $payload = validSiteSpecPayload();
    $payload['initialVisibility'] = 'public';

    $result = ValidateSiteSpecAction::run($payload, ['default'], ['page'], ['content']);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKey('acknowledgePublic');
});

it('validates cross references and remote media requirements', function (): void {
    $payload = validSiteSpecPayload();
    $payload['navigations'] = [[
        'key' => 'main',
        'pageSlugs' => ['missing-page'],
    ]];
    $payload['media'] = [
        'logo' => 'https://example.com/logo.png',
        'images' => ['missing-page' => 'https://example.com/image.png'],
    ];
    $payload['extensions'] = ['Not a Composer package'];

    $result = ValidateSiteSpecAction::run($payload, ['default'], ['page'], ['content']);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKeys([
            'navigations.0.pageSlugs.0',
            'media.sourceUrl',
            'media.images.missing-page',
            'extensions.0',
        ]);
});

it('allows a page in different navigations but rejects duplicates within one navigation', function (): void {
    $payload = validSiteSpecPayload();
    $payload['navigations'] = [
        ['key' => 'main', 'pageSlugs' => ['home']],
        ['key' => 'footer', 'pageSlugs' => ['home']],
    ];

    $valid = ValidateSiteSpecAction::run($payload, ['default'], ['page'], ['content']);

    $payload['navigations'][0]['pageSlugs'] = ['home', 'home'];
    $invalid = ValidateSiteSpecAction::run($payload, ['default'], ['page'], ['content']);

    expect($valid['valid'])->toBeTrue()
        ->and($invalid['valid'])->toBeFalse()
        ->and($invalid['errors'])->toHaveKey('navigations.0.pageSlugs.1');
});

it('sanitises section html through the rich text profile, dropping inline styles, handlers and unsafe links', function (): void {
    $sanitised = SanitizeSiteSpecSectionHtmlAction::run(
        '<section><h2 style="color:red" onclick="steal()">Intro</h2><a href="javascript:alert(1)">Go</a><iframe src="https://example.com"></iframe></section>',
    );

    expect($sanitised)->toContain('Intro')
        ->not->toContain('style=')
        ->not->toContain('onclick')
        ->not->toContain('javascript:')
        ->not->toContain('<iframe');
});

it('rejects page meta keys that have their own validated field, naming the field to use', function (string $key, string $field): void {
    $payload = validSiteSpecPayload();
    $payload['pages'][0]['meta'] = [$key => 'x', 'custom' => 'kept'];

    $result = ValidateSiteSpecAction::run($payload, [], [], []);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKey('pages.0.meta.' . $key)
        ->and($result['errors']['pages.0.meta.' . $key][0])->toContain($field)
        ->and($result['errors'])->not->toHaveKey('pages.0.meta.custom');
})->with([
    'robots' => ['robots', 'initialVisibility'],
    'noindex' => ['noindex', 'initialVisibility'],
    'visibility' => ['visibility', 'pages.0.visibility'],
    'image_id' => ['image_id', 'media.images'],
    'image_media_id' => ['image_media_id', 'media.images'],
]);

it('refuses a formatted heading that is longer than the page form takes, before anything is imported', function (string $key): void {
    $payload = validSiteSpecPayload();
    $payload['pages'][0]['meta'] = [$key => '<em>' . str_repeat('a', 1001) . '</em>'];
    $payload['pages'][] = ['name' => 'About', 'slug' => 'about', 'meta' => [$key => '<em>About</em> us']] + $payload['pages'][0];

    $result = ValidateSiteSpecAction::run($payload, [], [], []);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKey('pages.0.meta.' . $key)
        ->and($result['errors'])->not->toHaveKey('pages.1.meta.' . $key);
})->with(['title_html', 'hero_title_html']);

it('validates a page meta slug with the same rule as the page slug', function (): void {
    $invalid = validSiteSpecPayload();
    $invalid['pages'][0]['meta'] = ['slug' => '../admin'];
    $valid = validSiteSpecPayload();
    $valid['pages'][0]['meta'] = ['slug' => 'our-story'];
    $home = validSiteSpecPayload();
    $home['pages'][0]['meta'] = ['slug' => '/'];

    expect(ValidateSiteSpecAction::run($invalid, [], [], [])['errors'])->toHaveKey('pages.0.meta.slug')
        ->and(ValidateSiteSpecAction::run($valid, [], [], [])['valid'])->toBeTrue()
        ->and(ValidateSiteSpecAction::run($home, [], [], [])['valid'])->toBeTrue();
});

it('still accepts page meta that no field covers', function (): void {
    $payload = validSiteSpecPayload();
    $payload['pages'][0]['meta'] = ['custom' => 'kept', 'title' => 'SEO title'];

    expect(ValidateSiteSpecAction::run($payload, [], [], [])['valid'])->toBeTrue();
});

it('publishes the reserved page meta keys in the JSON schema', function (): void {
    $meta = CapellSiteSpecSchema::toArray()['properties']['pages']['items']['properties']['meta'];

    expect($meta['propertyNames']['not']['enum'])->toBe(CapellSiteSpecConstraints::RESERVED_PAGE_META_KEYS);
});
