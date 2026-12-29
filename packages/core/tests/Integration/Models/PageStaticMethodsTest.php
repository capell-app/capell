<?php

declare(strict_types=1);

use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;

it('getMorphRelations loads the translation and address of the language asked for', function (): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $page = Page::factory()->withTranslations([$english, $french])->createOne();

    foreach ([$english, $french] as $language) {
        $loaded = Page::query()->with(Page::getMorphRelations($language))->whereKey($page->id)->sole();

        expect($loaded->relationLoaded('site'))->toBeTrue()
            ->and($loaded->relationLoaded('blueprint'))->toBeTrue()
            ->and($loaded->relationLoaded('layout'))->toBeTrue()
            ->and($loaded->translation?->language_id)->toBe($language->id)
            ->and($loaded->pageUrl?->language_id)->toBe($language->id);
    }
});

it('getDefaultType returns the first page type of the group in order', function (): void {
    $group = 'pages';

    Blueprint::factory()->site()->create(['group' => $group, 'order' => 1]);
    Blueprint::factory()->page()->create(['group' => 'other', 'order' => 1]);
    Blueprint::factory()->page()->create(['group' => $group, 'order' => 3]);
    $first = Blueprint::factory()->page()->create(['group' => $group, 'order' => 2]);

    expect(Page::getDefaultType($group)?->id)->toBe($first->id);
});

it('never defaults content pages to a system blueprint', function (?string $group): void {
    Blueprint::factory()->page()->group(BlueprintGroupEnum::System->value)->default()->create(['order' => 0]);
    $contentType = Blueprint::factory()->page()->group('marketing')->create(['order' => 10]);

    expect(Page::getDefaultType($group)?->id)->toBe($contentType->id);
})->with([null, 'default', 'page', 'marketing']);

it('has no content page default when only system blueprints exist', function (): void {
    Blueprint::factory()->page()->group(BlueprintGroupEnum::System->value)->default()->createOne();

    expect(Page::getDefaultType(null))->toBeNull();
});

it('getSiteHomePage returns published home page for site and language', function (): void {
    // Arrange: site with a default language
    /** @var Site $site */
    $site = Site::factory()->createOne();
    /** @var Language $language */
    $language = $site->language; // default language from factory relation

    // Create a home Blueprint
    /** @var Blueprint $homeType */
    $homeType = Blueprint::factory()->page()->create(['key' => 'home']);

    // Create published home page
    /** @var Page $home */
    $home = Page::factory()->createOne([
        'site_id' => $site->id,
        'blueprint_id' => $homeType->id,
    ]);

    // Attach translation and url for language
    Translation::factory()->translatable($home)->for($language)->create();
    PageUrl::factory()->page($home)->for($site)->create(['language_id' => $language->id]);

    // A non-home page should not be returned
    $normalType = Blueprint::factory()->page()->create(['key' => 'normal']);
    Page::factory()->createOne([
        'site_id' => $site->id,
        'blueprint_id' => $normalType->id,
    ]);

    // Act
    $found = Page::getSiteHomePage($site, $language);
    $found = expectPresent($found);

    // Assert
    expect($found)->not()->toBeNull();
    expect($found->id)->toBe($home->id);
});

it('getFirstPageByTypeForSite returns first published page of given type with language constraints', function (): void {
    // Arrange: site & language
    $site = Site::factory()->createOne();
    $language = $site->language;

    // Blueprint key
    $key = 'blog';
    $type = Blueprint::factory()->page()->create(['key' => $key]);

    $published = Page::factory()->createOne(['site_id' => $site->id, 'blueprint_id' => $type->id]);

    // Required translation & url records for language
    Translation::factory()->translatable($published)->for($language)->create();
    PageUrl::factory()->page($published)->for($site)->create(['language_id' => $language->id]);

    // Act: fetch first page by type
    $found = Page::getFirstPageByTypeForSite($key, $site, $language);
    $found = expectPresent($found);

    // Assert: should be the published page
    expect($found)->not()->toBeNull();
    expect($found->id)->toBe($published->id);

    // And respects modifyQueryUsing callback
    $other = Page::factory()->createOne(['site_id' => $site->id, 'blueprint_id' => $type->id]);
    Translation::factory()->translatable($other)->for($language)->create();
    PageUrl::factory()->page($other)->for($site)->create(['language_id' => $language->id]);

    $foundOther = Page::getFirstPageByTypeForSite($key, $site, $language, function (BuilderContract $query) use ($published): void {
        $query->where('pages.id', '!=', $published->id);
    });

    expect($foundOther?->id)->toBe($other->id);
});

it('getTypes returns mapping of blueprint_id to type name for all blueprints present in pages', function (): void {
    // Arrange: create several types
    [$typeA, $typeB, $typeC] = Blueprint::factory()
        ->forEachSequence(
            ['name' => 'TypeA'],
            ['name' => 'TypeB'],
            ['name' => 'TypeC'],
        )
        ->create();

    // Create pages for each type
    Page::factory()
        ->forEachSequence(
            ['blueprint_id' => $typeA->id],
            ['blueprint_id' => $typeB->id],
            ['blueprint_id' => $typeC->id],
        )
        ->create();

    // Act
    $types = Page::getTypes();

    // Assert: should return array mapping blueprint_id => type name
    expect($types)->toBeArray()
        ->toHaveKey($typeA->id)
        ->toHaveKey($typeB->id)
        ->toHaveKey($typeC->id)
        ->and($types[$typeA->id])->toBe('TypeA')
        ->and($types[$typeB->id])->toBe('TypeB')
        ->and($types[$typeC->id])->toBe('TypeC');
});
