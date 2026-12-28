<?php

declare(strict_types=1);

namespace Capell\Frontend\Tests\Feature;

use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Support\Facades\Blade;

require_once dirname(__DIR__, 4) . '/tests/Support/DomQuery.php';

it('uses localized media alt text for rendered frontend images', function (): void {
    $language = Language::factory()->english()->create();
    $media = Media::factory()->image()->create([
        'model_type' => 'frontend-media-test',
        'model_id' => 1,
        'name' => 'Fallback image name',
        'custom_properties' => [
            'width' => 640,
            'height' => 360,
        ],
    ]);

    Translation::factory()
        ->language($language)
        ->for($media, 'translatable')
        ->create([
            'title' => 'Editorial image title',
            'meta' => [
                'alt' => 'Localized editorial alt text',
                'caption' => 'Localized caption',
            ],
        ]);

    resolve(FrontendState::class)
        ->withLanguage($language)
        ->withTheme(Theme::factory()->defaultMeta()->create());

    $html = Blade::render(
        '<x-capell::media :media="$media" />',
        ['media' => $media],
    );

    expect($html)
        ->toContain('alt="Localized editorial alt text"')
        ->toContain('loading="lazy"')
        ->not->toContain('alt="Fallback image name"');
});

it('eagerly loads only media identified as the lcp candidate by its canonical url', function (): void {
    $language = Language::factory()->english()->create();
    $images = Media::factory()->model(Site::factory()->createOne());
    $media = $images->createOne(['name' => 'Hero image', 'generated_conversions' => ['medium' => true]]);
    $other = $images->createOne(['name' => 'Another image']);

    resolve(FrontendState::class)
        ->withLanguage($language)
        ->withTheme(Theme::factory()->defaultMeta()->create())
        ->setFrontendData('lcpMediaUrl', $media->getFullUrl());

    $html = Blade::render(
        '<x-capell::media :media="$media" width="640" height="360" />',
        ['media' => $media],
    );
    $otherHtml = Blade::render(
        '<x-capell::media :media="$media" width="640" height="360" />',
        ['media' => $other],
    );

    // The page shows a smaller copy of the image, and is still told that this is the one.
    expect($html)
        ->not->toContain('src="' . $media->getFullUrl() . '"')
        ->toContain('loading="eager"')
        ->toContain('fetchpriority="high"')
        ->and($otherHtml)->toContain('loading="lazy"')
        ->not->toContain('fetchpriority="high"');
});

it('preserves an explicit eager loading choice for non lcp media', function (): void {
    $language = Language::factory()->english()->create();
    $media = Media::factory()->image()->create([
        'model_type' => 'frontend-media-test',
        'model_id' => 1,
        'name' => 'Above fold image',
        'custom_properties' => [
            'width' => 640,
            'height' => 360,
        ],
    ]);

    resolve(FrontendState::class)
        ->withLanguage($language)
        ->withTheme(Theme::factory()->defaultMeta()->create());

    $html = Blade::render(
        '<x-capell::media :media="$media" loading="eager" />',
        ['media' => $media],
    );

    expect($html)
        ->toContain('loading="eager"')
        ->not->toContain('fetchpriority="high"');
});

it('does not promote every content component image to lcp priority', function (): void {
    $language = Language::factory()->english()->create();
    $media = Media::factory()->image()->create([
        'model_type' => 'frontend-media-test',
        'model_id' => 1,
        'name' => 'Supporting content image',
        'custom_properties' => [
            'width' => 640,
            'height' => 360,
        ],
    ]);

    resolve(FrontendState::class)
        ->withLanguage($language)
        ->withTheme(Theme::factory()->defaultMeta()->create());

    $html = Blade::render(
        '<x-capell::content :image="$media" title="Supporting content" />',
        ['media' => $media],
    );

    expect($html)
        ->toContain('loading="lazy"')
        ->not->toContain('fetchpriority="high"');
});

it('renders an empty alt attribute for decorative media', function (): void {
    $language = Language::factory()->english()->create();
    $media = Media::factory()->image()->create([
        'model_type' => 'frontend-media-test',
        'model_id' => 1,
        'name' => 'Decorative fallback name',
        'custom_properties' => [
            'width' => 640,
            'height' => 360,
        ],
    ]);

    Translation::factory()
        ->language($language)
        ->for($media, 'translatable')
        ->create([
            'meta' => [
                'alt' => 'Ignored decorative alt',
                'decorative' => true,
            ],
        ]);

    resolve(FrontendState::class)
        ->withLanguage($language)
        ->withTheme(Theme::factory()->defaultMeta()->create());

    $html = Blade::render(
        '<x-capell::media :media="$media" />',
        ['media' => $media],
    );

    expect($html)
        ->toContain('alt=""')
        ->not->toContain('Ignored decorative alt');
});

it('reads out the text a picture has of its own wherever the picture stands beside a title', function (string $template, array $meta, string $title, string $expected): void {
    $language = Language::factory()->english()->create();
    $media = Media::factory()->image()->create([
        'model_type' => 'frontend-media-test',
        'model_id' => 1,
        'name' => 'harbour-dsc-0042',
        'custom_properties' => ['width' => 640, 'height' => 360],
    ]);
    Translation::factory()->language($language)->for($media, 'translatable')->create(['meta' => $meta]);

    resolve(FrontendState::class)
        ->withLanguage($language)
        ->withTheme(Theme::factory()->defaultMeta()->create());

    $html = Blade::render($template, ['media' => $media, 'title' => $title]);

    expect(domAttribute(domElement(domXPath($html), '//img[@alt]'), 'alt'))->toBe($expected);
})->with([
    'content' => ['<x-capell::content :image="$media" :title="$title" />'],
    'card' => ['<x-capell::asset.index :image="$media" :title="$title" />'],
    'tile' => ['<x-capell::asset.tile :image="$media" :title="$title" />'],
])->with([
    'own text, no title' => [['alt' => 'Boats in the harbour'], '', 'Boats in the harbour'],
    'own text beside a title' => [['alt' => 'Boats in the harbour'], 'Our town', 'Boats in the harbour'],
    'decoration without a title' => [['alt' => 'Unused', 'decorative' => true], '', ''],
    'decoration beside a title' => [['alt' => 'Unused', 'decorative' => true], 'Our town', ''],
    'no text of its own' => [[], 'Our town', 'Our town'],
]);

it('reads out the own text of a picture listed as media', function (): void {
    $language = Language::factory()->english()->create();
    $media = Media::factory()->image()->create(['model_type' => 'frontend-media-test', 'model_id' => 1]);
    Translation::factory()->language($language)->for($media, 'translatable')->create(['meta' => ['alt' => 'Boats in the harbour']]);
    resolve(FrontendState::class)->withLanguage($language)->withTheme(Theme::factory()->defaultMeta()->create());

    expect(Blade::render('<x-capell::media.asset :asset="$media" :loop="null" />', ['media' => $media]))
        ->toContain('alt="Boats in the harbour"');
});

it('keeps a name on the link around a decorative picture in a tile', function (): void {
    $language = Language::factory()->english()->create();
    $media = Media::factory()->image()->create(['model_type' => 'frontend-media-test', 'model_id' => 1]);
    Translation::factory()->language($language)->for($media, 'translatable')->create(['meta' => ['decorative' => true]]);
    resolve(FrontendState::class)->withLanguage($language)->withTheme(Theme::factory()->defaultMeta()->create());

    $html = Blade::render('<x-capell::asset.tile :image="$media" title="Our town" url="/town" />', ['media' => $media]);

    expect(domAttribute(domElement(domXPath($html), '//a[img]'), 'title'))->toBe('Our town');
});
