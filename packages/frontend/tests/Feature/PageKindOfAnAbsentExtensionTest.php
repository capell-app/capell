<?php

declare(strict_types=1);

use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Enums\LivewirePageComponentEnum;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Enums\UrlParamTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Support\Loader\PageLoader;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

const RECIPE_COMPONENT = 'capell-recipes::page.recipe';

/** @return array{site: Site, domain: string, recipe: PageUrl, below: Page} */
function siteWithAPageOfAnotherExtension(): array
{
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    $kind = Blueprint::factory()->page()->createOne([
        'meta' => ['component' => RECIPE_COMPONENT, 'livewire' => true, 'url_params' => ['page' => UrlParamTypeEnum::Int->value]],
    ]);
    $recipe = Page::factory()->site($site)->withTranslations(data: ['title' => 'Leek soup'], slug: 'leek-soup')->published()
        ->createOne(['blueprint_id' => $kind->getKey(), 'meta' => null]);
    $below = Page::factory()->site($site)->withTranslations(data: ['title' => 'Shopping list'], slug: 'shopping')->published()
        ->createOne(['parent_id' => $recipe->id, 'meta' => null]);

    return [
        'site' => $site,
        'domain' => $site->siteDomains->firstOrFail()->full_url,
        'recipe' => $recipe->pageUrls()->whereNull('type')->firstOrFail(),
        'below' => $below,
    ];
}

function bringTheExtensionBack(): void
{
    resolve(RenderableRegistry::class)->register(new RenderableDefinitionData(
        key: RECIPE_COMPONENT,
        type: RenderableTypeEnum::Page,
        livewire: LivewirePageComponentEnum::Default->value,
    ));
}

/** @return list<string|null> */
function listedTitles(Site $site): array
{
    return array_values(PageLoader::list(new PageListingRequestData(language: $site->language, site: $site, useCache: false))
        ->map(static fn (Page $page): ?string => $page->title)->all());
}

it('answers "not found" at the address of a record whose type is gone with its extension', function (): void {
    ['domain' => $domain, 'recipe' => $recipe] = siteWithAPageOfAnotherExtension();
    $address = $recipe->replicate();
    $address->forceFill(['url' => '/gone', 'pageable_type' => 'gone_record', 'pageable_id' => 1])->saveQuietly();

    $this->get($domain . '/gone')->assertNotFound();
});

it('answers "not found" for a page whose extension is absent, and logs it once', function (): void {
    ['recipe' => $recipe] = siteWithAPageOfAnotherExtension();
    $logged = [];
    Log::listen(static function (MessageLogged $line) use (&$logged): void {
        if (($line->context['component'] ?? null) === RECIPE_COMPONENT) {
            $logged[] = [$line->level, $line->context['extension']];
        }
    });

    $this->get($recipe->fullUrl())->assertNotFound();
    Cache::forget('capell:frontend:url-miss:generation');
    $this->get($recipe->fullUrl())->assertNotFound();
    $this->get($recipe->fullUrl() . '/2')->assertNotFound();

    expect($logged)->toBe([['warning', 'Recipes']]);
});

it('names such a page in no list', function (): void {
    ['site' => $site, 'domain' => $domain, 'below' => $below] = siteWithAPageOfAnotherExtension();

    foreach (['/llms.txt', '/agent/v1/navigation'] as $list) {
        expect($this->get($domain . $list)->assertOk()->getContent())->toContain('Shopping list')->not->toContain('Leek soup');
    }

    expect(listedTitles($site))->toContain('Shopping list')->not->toContain('Leek soup')
        ->and(PageLoader::getPageAncestors($below, $site->language, $site))->toBeNull();
});

it('shows and lists the page as before once the extension is back', function (): void {
    ['site' => $site, 'domain' => $domain, 'recipe' => $recipe] = siteWithAPageOfAnotherExtension();
    $before = Page::query()->findOrFail($recipe->pageable_id)->getAttributes();
    $this->get($recipe->fullUrl())->assertNotFound();
    Cache::flush();
    bringTheExtensionBack();

    $this->get($recipe->fullUrl())->assertOk()->assertSee('Leek soup');
    expect($this->get($domain . '/llms.txt')->getContent())->toContain('Leek soup')
        ->and(listedTitles($site))->toContain('Leek soup')
        ->and(Page::query()->findOrFail($recipe->pageable_id)->getAttributes())->toBe($before);
});

it('leaves a page alone that is drawn from its layout, whatever component its type names', function (): void {
    ['site' => $site, 'recipe' => $recipe] = siteWithAPageOfAnotherExtension();
    Blueprint::query()->where('component', RECIPE_COMPONENT)->firstOrFail()->forceFill(['is_livewire' => false])->save();

    $this->get($recipe->fullUrl())->assertOk();
    expect(listedTitles($site))->toContain('Leek soup');
});
