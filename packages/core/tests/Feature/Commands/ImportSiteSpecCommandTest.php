<?php

declare(strict_types=1);

use Capell\Core\Actions\ApplySiteSpecPagePropertiesAction;
use Capell\Core\Actions\BuildSiteFromSpecFileAction;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\Properties\PromoteBlueprintFieldAction;
use Capell\Core\Actions\ResolvePublicPageByUrlAction;
use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecNavigationData;
use Capell\Core\Enums\PropertyType;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Command\Command;

beforeEach(function (): void {
    CreateDefaultLanguagesAction::run(['en']);
    Queue::fake();
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    config()->set('media-library.queue_conversions_by_default', true);
});

/** @return array<string, mixed> */
function importSiteSpecPayload(): array
{
    return [
        'site' => [
            'name' => 'Harbour Books',
            'businessName' => 'Harbour Books Ltd',
            'organisationType' => 'bookshop',
        ],
        'theme' => [
            'key' => 'default',
            'colors' => ['primary' => '#123456'],
        ],
        'pages' => [
            [
                'name' => 'Home',
                'slug' => 'home',
                'title' => 'Welcome',
                'pageType' => 'default',
                'order' => 0,
                'sections' => [['type' => 'content', 'content' => '<p>Hello.</p>']],
            ],
            [
                'name' => 'About',
                'slug' => 'about',
                'title' => 'About us',
                'pageType' => 'default',
                'order' => 1,
                'sections' => [['type' => 'content', 'content' => '<p>Independent booksellers.</p>']],
            ],
        ],
        'navigations' => [[
            'key' => 'main',
            'name' => 'Main navigation',
            'pageSlugs' => ['home', 'about'],
        ]],
        'media' => [
            'sourceUrl' => 'https://93.184.216.34',
            'logo' => 'https://93.184.216.34/logo.png',
            'images' => ['about' => 'https://93.184.216.34/about.png'],
        ],
        'extensions' => ['capell-app/navigation'],
        'initialVisibility' => 'public',
        'acknowledgePublic' => true,
    ];
}

/** @param array<string, mixed> $payload */
function writeSiteSpec(array $payload): string
{
    $path = tempnam(sys_get_temp_dir(), 'capell-site-spec-import-');

    throw_unless(is_string($path), RuntimeException::class, 'Unable to create a temporary SiteSpec fixture.');

    file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));

    return $path;
}

function importSiteSpecPng(): string
{
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z3h8AAAAASUVORK5CYII=', true);

    throw_unless(is_string($image), RuntimeException::class, 'Unable to decode the SiteSpec import PNG fixture.');

    return $image;
}

it('reports malformed JSON before validating fields without creating a site', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'capell-site-spec-import-');
    throw_unless(is_string($path), RuntimeException::class, 'Unable to create a temporary SiteSpec fixture.');
    file_put_contents($path, '{"secret":"do-not-print",');
    $siteCount = Site::query()->count();

    try {
        $command = $this->artisan('capell:site-spec-import', ['spec' => $path]);
        assert($command instanceof PendingCommand);
        $command->expectsOutputToContain('invalid JSON')
            ->doesntExpectOutputToContain('do-not-print')
            ->assertExitCode(Command::FAILURE)
            ->run();
        expect(Site::query()->count())->toBe($siteCount);
    } finally {
        unlink($path);
    }
});

it('continues to report field validation for valid incomplete JSON', function (): void {
    $path = writeSiteSpec([]);
    $siteCount = Site::query()->count();

    try {
        $command = $this->artisan('capell:site-spec-import', ['spec' => $path]);
        assert($command instanceof PendingCommand);
        $command->expectsOutputToContain(__('capell::message.site_spec_import_validation_failed'))
            ->assertExitCode(Command::FAILURE)
            ->run();
        expect(Site::query()->count())->toBe($siteCount);
    } finally {
        unlink($path);
    }
});

it('round trips navigation media and extension state through the import command idempotently', function (): void {
    $image = importSiteSpecPng();
    Http::fake([
        'https://93.184.216.34/*' => Http::response($image, 200, [
            'Content-Type' => 'image/png',
            'Content-Length' => (string) strlen($image),
        ]),
    ]);
    CapellCore::markPackageInstalled('capell-app/navigation');
    resolve(SiteSpecApplierRegistry::class)->register(new class implements SiteSpecApplier
    {
        #[Override]
        public function key(): string
        {
            return 'navigation';
        }

        /** @param array<string, Page> $pagesBySlug */
        #[Override]
        public function apply(CapellSiteSpecData $spec, Site $site, array $pagesBySlug): void
        {
            $meta = is_array($site->meta) ? $site->meta : [];
            $meta['site_spec_test'] = [
                'navigation' => array_map(
                    static fn (CapellSiteSpecNavigationData $navigation): array => $navigation->toArray(),
                    $spec->navigations,
                ),
                'resolved_page_slugs' => array_keys($pagesBySlug),
                'apply_count' => (int) data_get($meta, 'site_spec_test.apply_count', 0) + 1,
            ];
            $site->meta = $meta;
            $site->save();
        }
    });
    $path = writeSiteSpec(importSiteSpecPayload());

    try {
        artisanCommand('capell:site-spec-import', ['spec' => $path])
            ->assertExitCode(Command::SUCCESS);
        artisanCommand('capell:site-spec-import', ['spec' => $path])
            ->assertExitCode(Command::SUCCESS);
    } finally {
        unlink($path);
    }

    $site = Site::query()->where('name', 'Harbour Books')->firstOrFail();
    $about = Page::query()->whereBelongsTo($site)->where('name', 'About')->firstOrFail();

    expect(Site::query()->count())->toBe(1)
        ->and(Page::query()->whereBelongsTo($site)->count())->toBe(2)
        ->and(data_get($site->meta, 'site_spec_test.navigation.0.key'))->toBe('main')
        ->and(data_get($site->meta, 'site_spec_test.resolved_page_slugs'))->toBe(['home', 'about'])
        ->and(data_get($site->meta, 'site_spec_test.apply_count'))->toBe(1)
        ->and($site->getMedia('logo'))->toHaveCount(1)
        ->and($about->getMedia('image'))->toHaveCount(1)
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/navigation')->exists())->toBeTrue();

    Http::assertSentCount(2);
});

it('refuses a spec whose requested extension is not installed before fetching media', function (): void {
    Http::fake();
    $payload = importSiteSpecPayload();
    $payload['extensions'] = ['vendor/missing-extension'];
    $path = writeSiteSpec($payload);

    try {
        artisanCommand('capell:site-spec-import', ['spec' => $path])
            ->assertExitCode(Command::FAILURE);
    } finally {
        unlink($path);
    }

    expect(Site::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('requires a package-owned navigation applier before fetching media', function (): void {
    Http::fake();
    CapellCore::markPackageInstalled('capell-app/navigation');
    $path = writeSiteSpec(importSiteSpecPayload());

    try {
        artisanCommand('capell:site-spec-import', ['spec' => $path])
            ->assertExitCode(Command::FAILURE);
    } finally {
        unlink($path);
    }

    expect(Site::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('only exposes the coming soon homepage for a private import', function (bool $public): void {
    Http::preventStrayRequests();
    $payload = importSiteSpecPayload();
    $payload['initialVisibility'] = $public ? 'public' : 'private';
    $payload['acknowledgePublic'] = $public;
    $payload['media'] = ['images' => []];
    $payload['extensions'] = [];
    $payload['navigations'] = [];
    // The first published page follows spec ordering, not array position.
    $payload['pages'] = array_reverse($payload['pages']);
    $path = writeSiteSpec($payload);

    try {
        artisanCommand('capell:site-spec-import', ['spec' => $path])->assertSuccessful();
        artisanCommand('capell:site-spec-import', ['spec' => $path])->assertSuccessful();
    } finally {
        unlink($path);
    }

    $site = Site::query()->where('name', 'Harbour Books')->firstOrFail();
    $home = Page::query()->whereBelongsTo($site)->where('name', 'Home')->firstOrFail();
    $about = Page::query()->whereBelongsTo($site)->where('name', 'About')->firstOrFail();
    $homeUrl = $home->pageUrls()->firstOrFail()->url;
    $aboutUrl = $about->pageUrls()->firstOrFail()->url;
    $homeResolution = ResolvePublicPageByUrlAction::run($site, $site->language, $homeUrl);
    $aboutResolution = ResolvePublicPageByUrlAction::run($site, $site->language, $aboutUrl);

    expect(Page::query()->whereBelongsTo($site)->count())->toBe(2)
        ->and($homeResolution->page?->getKey())->toBe($home->getKey())
        ->and($homeResolution->fields->content)->toBe($public ? '<p>Hello.</p>' : '<h1>Coming soon</h1><p>This site is being prepared.</p>')
        ->and($about->translation?->content)->toBe('<p>Independent booksellers.</p>')
        ->and(PublishSentinel::isDraftValue($about->visible_from))->toBe(! $public)
        ->and($aboutResolution->page?->getKey())->toBe($public ? $about->getKey() : null)
        ->and(Page::query()->whereBelongsTo($site)->publishedDate()->count())->toBe($public ? 2 : 1);
    Http::assertNothingSent();
})->with(['private' => false, 'acknowledged public' => true]);

it('dates the pages an import publishes at the moment of the import, and they are live at once', function (bool $public): void {
    $this->freezeSecond();
    $payload = importSiteSpecPayload();
    $payload['initialVisibility'] = $public ? 'public' : 'private';
    $payload['acknowledgePublic'] = $public;
    $payload['media'] = ['images' => []];
    $payload['extensions'] = [];
    $payload['navigations'] = [];
    $path = writeSiteSpec($payload);

    try {
        $site = BuildSiteFromSpecFileAction::run($path);
    } finally {
        unlink($path);
    }

    $live = $site->pages()->publishedDate()->orderBy('id')->get();

    expect($live->pluck('name')->all())->toBe($public ? ['Home', 'About'] : ['Home']);

    foreach ($live as $page) {
        expect($page->visible_from?->toDateTimeString())->toBe(now()->toDateTimeString())
            ->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
    }
})->with(['private' => false, 'acknowledged public' => true]);

it('requires an explicit legacy privacy audit and repairs identical private imports without undoing publication decisions', function (): void {
    $payload = importSiteSpecPayload();
    $payload['initialVisibility'] = 'private';
    $payload['acknowledgePublic'] = false;
    $payload['media'] = ['images' => []];
    $payload['extensions'] = [];
    $payload['navigations'] = [];
    $payload['pages'][] = array_merge($payload['pages'][1], ['name' => 'Published', 'slug' => 'published']);
    $path = writeSiteSpec($payload);

    try {
        $site = BuildSiteFromSpecFileAction::run($path);
        $meta = $site->meta;
        unset($meta['site_spec_privacy_version']);
        $site->update(['meta' => $meta]);
        $about = $site->pages()->where('name', 'About')->firstOrFail();
        $published = $site->pages()->where('name', 'Published')->firstOrFail();
        $about->update(['visible_from' => null]);
        $published->update(['visible_from' => now()->subDays(3)]);
        $publicationDate = $published->visible_from;

        // A matching hash must no longer silently certify unsafe legacy state.
        artisanCommand('capell:site-spec-import', ['spec' => $path, '--audit-private' => true])->assertSuccessful();
        expect($about->fresh()->visible_from)->toBeNull();
        artisanCommand('capell:site-spec-import', ['spec' => $path])->assertFailed();
        artisanCommand('capell:site-spec-import', ['spec' => $path, '--repair-private' => true])->assertSuccessful();
        artisanCommand('capell:site-spec-import', ['spec' => $path])->assertSuccessful();

        expect(PublishSentinel::isDraftValue($about->fresh()->visible_from))->toBeTrue()
            ->and($published->fresh()->visible_from->equalTo($publicationDate))->toBeTrue()
            ->and(ResolvePublicPageByUrlAction::run($site->fresh(), $site->language, $about->pageUrls()->firstOrFail()->url)->page)->toBeNull()
            ->and($site->fresh()->meta['site_spec_privacy_version'])->toBe(2);
    } finally {
        unlink($path);
    }
});

it('refuses to repair a different original spec without creating a replacement site', function (): void {
    $payload = importSiteSpecPayload();
    $payload['initialVisibility'] = 'private';
    $payload['acknowledgePublic'] = false;
    $payload['media'] = ['images' => []];
    $payload['extensions'] = [];
    $payload['navigations'] = [];
    $path = writeSiteSpec($payload);
    try {
        artisanCommand('capell:site-spec-import', ['spec' => $path, '--repair-private' => true])->assertFailed();
        expect(Site::query()->count())->toBe(0);
    } finally {
        unlink($path);
    }
});

it('preserves explicitly reviewed legacy null publication decisions during repair', function (): void {
    $payload = importSiteSpecPayload();
    $payload['initialVisibility'] = 'private';
    $payload['acknowledgePublic'] = false;
    $payload['media'] = ['images' => []];
    $payload['extensions'] = [];
    $payload['navigations'] = [];
    $path = writeSiteSpec($payload);

    try {
        $site = BuildSiteFromSpecFileAction::run($path);
        $meta = $site->meta;
        unset($meta['site_spec_privacy_version']);
        $site->update(['meta' => $meta]);
        $about = $site->pages()->where('name', 'About')->firstOrFail();
        $about->update(['visible_from' => null]);
        artisanCommand('capell:site-spec-import', ['spec' => $path, '--repair-private' => true, '--keep-published' => ['about']])->assertSuccessful();
        artisanCommand('capell:site-spec-import', ['spec' => $path])->assertSuccessful();
        expect($about->fresh()->visible_from)->toBeNull()
            ->and(Page::query()->whereKey($about->id)->publishedDate()->exists())->toBeTrue();
    } finally {
        unlink($path);
    }
});

it('labels the page versions an import creates as imported in the single versions store', function (): void {
    $payload = importSiteSpecPayload();
    $payload['media'] = ['images' => []];
    $payload['extensions'] = [];
    $payload['navigations'] = [];
    $path = writeSiteSpec($payload);

    try {
        $site = BuildSiteFromSpecFileAction::run($path);
        $home = $site->pages()->where('name', 'Home')->firstOrFail();

        $revisions = PageRevision::query()->where('page_uuid', $home->uuid)->get();

        expect($revisions)->not->toBeEmpty()
            ->and($revisions->every(fn (PageRevision $revision): bool => $revision->versionSource() === PageVersionSource::Import))->toBeTrue();

        // Provenance is scoped to the import: a later ordinary save is an edit.
        $home->load(['translations', 'pageUrls']);
        $home->save();

        expect(PageRevision::query()->where('page_uuid', $home->uuid)->orderByDesc('version')->firstOrFail()->versionSource())
            ->toBe(PageVersionSource::Edit);
    } finally {
        unlink($path);
    }
});

/**
 * A spec with no remote assets whose About page sets typed property values,
 * against a `default` page type whose `sku` property only accepts ABC-1234
 * and whose `price` cannot be negative.
 *
 * @param  array<string, mixed>  $properties
 * @return array<string, mixed>
 */
function importSiteSpecWithProperties(array $properties): array
{
    $blueprint = Blueprint::query()->pageType()->where('key', 'default')->first()
        ?? Blueprint::factory()->page()->create(['key' => 'default']);
    $set = PropertySet::query()->firstOrCreate(['key' => 'test.catalogue'], ['name' => 'Catalogue']);
    PropertyDefinition::factory()->withConstraints(['pattern' => '[A-Z]{3}-[0-9]{4}', 'unique_per_site' => true])->create([
        'property_set_id' => $set->id,
        'key' => 'sku',
        'type' => PropertyType::Text,
    ]);
    PropertyDefinition::factory()->withConstraints(['min' => 0])->create([
        'property_set_id' => $set->id,
        'key' => 'price',
        'type' => PropertyType::Money,
    ]);
    BlueprintPropertySet::factory()->create(['blueprint_id' => $blueprint->id, 'property_set_id' => $set->id]);

    $payload = importSiteSpecPayload();
    $payload['media'] = ['images' => []];
    $payload['extensions'] = [];
    $payload['navigations'] = [];
    $payload['pages'][1]['properties'] = $properties;

    return $payload;
}

it('imports page property values that meet their property rules', function (array $properties): void {
    $path = writeSiteSpec(importSiteSpecWithProperties($properties));

    try {
        $site = BuildSiteFromSpecFileAction::run($path);
    } finally {
        unlink($path);
    }

    $about = $site->pages()->where('name', 'About')->firstOrFail();

    expect(PagePropertyValue::query()->where('page_id', $about->id)->whereNotNull('value_text')->value('value_text'))->toBe('ABC-1234')
        ->and(PagePropertyValue::query()->where('page_id', $about->id)->whereNotNull('value_number')->first()?->currency)->toBe('GBP');
})->with([
    'as bare and explicit values' => [['sku' => 'ABC-1234', 'price' => ['value' => 25, 'currency' => 'GBP']]],
    'by qualified key' => [['test.catalogue.sku' => ['value' => 'ABC-1234'], 'test.catalogue.price' => ['value' => 0, 'currency' => 'GBP']]],
]);

it('rejects an import whose property value breaks a rule, naming the page and property, and creates no site', function (array $properties, string $field, string $message): void {
    $siteCount = Site::query()->count();
    $path = writeSiteSpec(importSiteSpecWithProperties($properties));

    try {
        $command = $this->artisan('capell:site-spec-import', ['spec' => $path]);
        assert($command instanceof PendingCommand);
        $command->expectsOutputToContain(__('capell::message.site_spec_import_validation_failed'))
            // The console bullet list drops a message's closing full stop.
            ->expectsOutputToContain(sprintf('%s: %s', $field, rtrim($message, '.')))
            ->assertExitCode(Command::FAILURE)
            ->run();
    } finally {
        unlink($path);
    }

    expect(Site::query()->count())->toBe($siteCount)
        ->and(PagePropertyValue::query()->count())->toBe(0);
})->with([
    'a value in the wrong format' => [
        ['sku' => 'abc-1234'],
        'pages.about.properties.sku',
        'Sku is not in the format this field expects. Check the field help for an example and try again.',
    ],
    'a negative price' => [
        ['price' => ['value' => -5, 'currency' => 'GBP']],
        'pages.about.properties.price',
        'Price must be 0 or more. Enter a larger value.',
    ],
    'a price without a currency' => [
        ['price' => 25],
        'pages.about.properties',
        'Property "price" requires a currency code.',
    ],
    'a property the page type does not have' => [
        ['colour' => 'red'],
        'pages.about.properties.colour',
        'Property "colour" is not attached to this page\'s blueprint.',
    ],
]);

it('keeps the import fingerprint of a spec without page properties unchanged', function (): void {
    $payload = importSiteSpecPayload();
    $payload['media'] = ['images' => []];
    $payload['extensions'] = [];
    $payload['navigations'] = [];
    $withoutField = writeSiteSpec($payload);
    $payload['pages'][0]['properties'] = [];
    $withEmptyField = writeSiteSpec($payload);

    try {
        $first = BuildSiteFromSpecFileAction::run($withoutField);
        $second = BuildSiteFromSpecFileAction::run($withEmptyField);
    } finally {
        unlink($withoutField);
        unlink($withEmptyField);
    }

    expect($second->id)->toBe($first->id)
        ->and(Site::query()->count())->toBe(1);
});

it('writes an imported localised property value to the translation in the import language', function (): void {
    $page = Page::factory()->create();
    $other = Language::factory()->create();
    $imported = Language::factory()->create();
    Translation::factory()->translatable($page)->language($other)->create();
    $importedTranslation = Translation::factory()->translatable($page)->language($imported)->create();
    $set = PropertySet::factory()->create();
    PropertyDefinition::factory()->create([
        'property_set_id' => $set->id,
        'key' => 'tagline',
        'type' => PropertyType::Text,
        'localised' => true,
    ]);
    BlueprintPropertySet::factory()->create(['blueprint_id' => $page->blueprint_id, 'property_set_id' => $set->id]);

    ApplySiteSpecPagePropertiesAction::run($page, 'about', ['tagline' => 'Made to order'], (int) $imported->id);

    expect(PagePropertyValue::query()->where('page_id', $page->id)->sole()->translation_id)->toBe($importedTranslation->id);
});

it('reports a promoted page field that breaks its property rule against the page properties, and creates no site', function (): void {
    $siteCount = Site::query()->count();
    $payload = importSiteSpecWithProperties([]);
    $blueprint = Blueprint::query()->pageType()->where('key', 'default')->firstOrFail();
    $set = PropertySet::factory()->create();
    $definition = PropertyDefinition::factory()->withConstraints(['max_length' => 3])->create([
        'property_set_id' => $set->id,
        'key' => 'display_name',
        'type' => PropertyType::Text,
    ]);
    BlueprintPropertySet::factory()->create(['blueprint_id' => $blueprint->id, 'property_set_id' => $set->id]);
    PromoteBlueprintFieldAction::run($blueprint, $definition, 'name');
    $path = writeSiteSpec($payload);

    try {
        BuildSiteFromSpecFileAction::run($path);
        $this->fail('Expected the import to be refused.');
    } catch (ValidationException $validationException) {
        $keys = array_keys($validationException->errors());

        expect($keys)->toHaveCount(1)
            ->and($keys[0])->toMatch('/^pages\.[a-z0-9-]+\.properties\.display_name$/')
            ->and($validationException->errors()[$keys[0]][0])->toBe('Display Name must be 3 characters or fewer. Shorten the text.');
    } finally {
        unlink($path);
    }

    expect(Site::query()->count())->toBe($siteCount);
});

it('rejects an import whose page meta overrides a validated field and creates no site', function (): void {
    $payload = importSiteSpecPayload();
    $payload['pages'][0]['meta'] = ['slug' => '../admin', 'robots' => 'index,follow'];
    $path = writeSiteSpec($payload);

    try {
        $command = $this->artisan('capell:site-spec-import', ['spec' => $path]);
        assert($command instanceof PendingCommand);
        $command->expectsOutputToContain('pages.0.meta.slug')
            ->expectsOutputToContain('pages.0.meta.robots')
            ->assertExitCode(Command::FAILURE)
            ->run();
    } finally {
        unlink($path);
    }

    expect(Site::query()->where('name', 'Harbour Books')->exists())->toBeFalse();
});
