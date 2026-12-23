<?php

declare(strict_types=1);

use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Frontend\Actions\ResolveSystemPageAction;
use Illuminate\Database\Eloquent\Relations\Relation;

beforeEach(function (): void {
    config([
        'capell-frontend.html_cache' => false,
        'capell-frontend.write_html_cache' => false,
        'capell-frontend.system_pages.auto_create_missing' => true,
    ]);
});

/** @return array{Site, Language, Language} */
function deletedPageSite(): array
{
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french], siteDomainData: [
        'domain' => 'deleted.example.test', 'scheme' => 'http', 'port' => 8126, 'path' => null,
    ])->createOne();

    foreach ([[$english, 'We looked everywhere'], [$french, 'Page introuvable ici']] as [$language, $title]) {
        $errorPage = ResolveSystemPageAction::run(PageTypeEnum::NotFound->value, $site, $language);
        throw_unless($errorPage instanceof Page, RuntimeException::class, 'Expected the not-found page.');
        $errorPage->update(['content_structure_override' => ContentStructure::Html->value]);
        $errorPage->translations()->updateOrCreate(['language_id' => $language->getKey()], [
            'title' => $title,
            'content' => '<p>' . $title . '</p>',
        ]);
    }

    return [$site, $english, $french];
}

function deletedPageAddress(Site $site, Language $language, Page $page): string
{
    $domain = $site->siteDomains()->where('language_id', $language->getKey())->sole();
    throw_unless($domain instanceof SiteDomain, RuntimeException::class, 'Expected a site domain.');

    return $domain->full_url . PageUrl::withTrashed()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->where('language_id', $language->getKey())
        ->value('url');
}

it("answers a deleted page and the pages under it with the site's own page and status 410", function (): void {
    [$site, $english] = deletedPageSite();
    $page = Page::factory()->site($site)->withTranslations($english, [], slug: 'services')->published()->createOne();
    $child = Page::factory()->site($site)->withTranslations($english, [], slug: 'weddings')->published()
        ->createOne(['parent_id' => $page->getKey()]);

    $page->refresh()->delete();

    foreach ([$page, $child] as $deleted) {
        $this->get(deletedPageAddress($site, $english, $deleted))
            ->assertStatus(410)
            ->assertSeeText('We looked everywhere')
            ->assertSee('lang="en"', false)
            ->assertSee('noindex', false);
    }
});

it('answers a deleted address in the language of the address', function (): void {
    [$site, , $french] = deletedPageSite();
    $page = Page::factory()->site($site)->withTranslations($french, [], slug: 'mariages')->published()->createOne();
    $page->delete();

    $this->get(deletedPageAddress($site, $french, $page))
        ->assertStatus(410)
        ->assertSeeText('Page introuvable ici')
        ->assertSee('lang="fr"', false);
});

it('still answers 404 for an address that never existed', function (): void {
    [$site, $english] = deletedPageSite();
    $domain = $site->siteDomains()->where('language_id', $english->getKey())->sole();

    $this->get($domain->full_url . '/never-here')
        ->assertNotFound()
        ->assertSeeText('We looked everywhere');
});

it('answers 404 for a deleted page that visitors never saw', function (Closure $attributes): void {
    [$site, $english] = deletedPageSite();
    $page = Page::factory()->site($site)->withTranslations($english, [], slug: 'plans')->createOne($attributes());
    $page->delete();

    $this->travel(2)->days();

    $this->get(deletedPageAddress($site, $english, $page))->assertNotFound();
})->with([
    'a draft' => [fn (): array => ['visible_from' => PublishSentinel::draftValue()]],
    'deleted before its date' => [fn (): array => ['visible_from' => now()->addDay()]],
    'a type of page visitors cannot open' => [fn (): array => ['blueprint_id' => Blueprint::factory()->page()->createOne(['meta' => ['accessible' => false]])->getKey(), 'visible_from' => null]],
]);

it('answers 410 for a page that had ended before it was deleted', function (): void {
    [$site, $english] = deletedPageSite();
    $page = Page::factory()->site($site)->withTranslations($english, [], slug: 'sale')
        ->createOne(['visible_from' => now()->subWeek(), 'visible_until' => now()->subDay()]);
    $page->delete();

    $this->get(deletedPageAddress($site, $english, $page))->assertStatus(410);
});

it('answers 404 when only another site or another language had the address', function (string $kept): void {
    [$site, $english, $french] = deletedPageSite();
    $page = Page::factory()->site($site)->withTranslations($english, [], slug: 'services')->published()->createOne();
    $address = deletedPageAddress($site, $english, $page);
    $page->delete();
    $this->get($address)->assertStatus(410);

    PageUrl::withTrashed()->where('pageable_id', $page->getKey())->toBase()->update($kept === 'site'
        ? ['site_id' => Site::factory()->createOne()->getKey()]
        : ['language_id' => $french->getKey()]);

    $this->get($address)->assertNotFound();
})->with(['site', 'language']);

it('answers 410 when a deleted record of another page type leaves its address behind', function (): void {
    $article = new class extends Page
    {
        protected $table = 'pages';

        #[Override]
        public function getMorphClass(): string
        {
            return 'deleted-page-type';
        }
    };
    $morphMap = Relation::morphMap();
    Relation::morphMap(['deleted-page-type' => $article::class]);
    $this->beforeApplicationDestroyed(static function () use ($morphMap): void {
        Relation::morphMap($morphMap, false);
    });

    [$site, $english] = deletedPageSite();
    $page = Page::factory()->site($site)->withTranslations($english, [], slug: 'news')->published()->createOne();
    $address = deletedPageAddress($site, $english, $page);
    $page->delete();
    PageUrl::withTrashed()->where('pageable_id', $page->getKey())->where('url', '/news')
        ->update(['deleted_at' => null, 'pageable_type' => 'deleted-page-type']);

    $this->get($address)->assertStatus(410)->assertSeeText('We looked everywhere');
});

it('shows a plain page with status 410 when the site has no page of its own to show', function (): void {
    [$site, $english] = deletedPageSite();
    $page = Page::factory()->site($site)->withTranslations($english, [], slug: 'services')->published()->createOne();
    $page->delete();

    // Crawlers are answered without building the site's page.
    $this->get(deletedPageAddress($site, $english, $page), ['User-Agent' => 'Googlebot/2.1'])
        ->assertStatus(410)
        ->assertSeeText(__('capell-frontend::errors.gone_headline'));
});
