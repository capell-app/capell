<?php

declare(strict_types=1);

use Capell\Core\Actions\PublicRead\PageUrlIsPubliclyReadableAction;
use Capell\Core\Contracts\Agent\AgentPageSearch;
use Capell\Core\Contracts\PublicRead\KeepsRecordsOutOfLists;
use Capell\Core\Contracts\PublicRead\KnowsWhetherRecordsStayOutOfLists;
use Capell\Core\Data\Agent\AgentSearchResultData;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\PublicReadRequestMemo;
use Capell\Core\Support\PublicRead\PublicListingRegistry;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Support\Loader\PageLoader;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** @return array{site: Site, domain: string, listed: PageUrl, quiet: PageUrl} */
function siteWithAPageOutOfLists(): array
{
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    $home = Page::factory()->site($site)->home()->withTranslations(data: ['title' => 'Home'], slug: '/')->published()->createOne(['meta' => null]);
    $address = static fn (string $title, string $slug): PageUrl => Page::factory()->site($site)
        ->withTranslations(data: ['title' => $title, 'content' => '<p>Bring a coat.</p>'], slug: $slug)->published()
        ->createOne(['parent_id' => $home->id, 'meta' => null])
        ->pageUrls()->whereNull('type')->firstOrFail();

    return [
        'site' => $site,
        'domain' => $site->siteDomains->firstOrFail()->full_url,
        'listed' => $address('Open day', 'open-day'),
        'quiet' => $address('Quiet supper', 'quiet-supper'),
    ];
}

/** @param list<int|string> $kept */
function keepOutOfLists(array $kept, bool $fails = false, string $type = 'page'): KeepsRecordsOutOfLists
{
    $records = new class($kept, $fails, $type) implements KeepsRecordsOutOfLists
    {
        /** @var list<list<int|string>> */
        public array $asked = [];

        /** @param list<int|string> $kept */
        public function __construct(private readonly array $kept, private readonly bool $fails, private readonly string $type) {}

        public function pageableType(): string
        {
            return $this->type;
        }

        public function keptOutOfLists(array $ids): array
        {
            $this->asked[] = $ids;
            throw_if($this->fails, RuntimeException::class, 'The answer cannot be read.');

            return array_values(array_intersect($ids, $this->kept));
        }
    };
    resolve(PublicListingRegistry::class)->register($records);

    return $records;
}

it('says whether any record stays out of lists, and says yes when a type cannot tell', function (): void {
    $any = static function (?int $siteId = null): bool {
        app()->forgetScopedInstances();

        return resolve(PublicListingRegistry::class)->anyStayOutOfLists($siteId);
    };
    expect($any())->toBeFalse();

    $records = new class implements KeepsRecordsOutOfLists, KnowsWhetherRecordsStayOutOfLists
    {
        /** @var list<int> */
        public array $sites = [];

        public bool $fails = false;

        public function pageableType(): string
        {
            return 'test-record';
        }

        public function keptOutOfLists(array $ids): array
        {
            return [];
        }

        public function anyStayOutOfLists(?int $siteId = null): bool
        {
            throw_if($this->fails, RuntimeException::class, 'The answer cannot be read.');

            return $siteId === null ? $this->sites !== [] : in_array($siteId, $this->sites, true);
        }
    };
    resolve(PublicListingRegistry::class)->register($records);
    expect($any())->toBeFalse();

    $records->sites = [7];
    expect([$any(), $any(7), $any(8)])->toBe([true, true, false]);

    $records->fails = true;
    expect($any(8))->toBeTrue();

    $records->fails = false;
    keepOutOfLists([]);
    expect($any(8))->toBeTrue();
});

it('opens a record that stays out of lists at its own address, and names it in none', function (): void {
    ['domain' => $domain, 'quiet' => $quiet] = siteWithAPageOutOfLists();
    keepOutOfLists([$quiet->pageable_id]);

    $this->get($quiet->fullUrl())->assertOk()->assertSee('Quiet supper');
    expect(PageUrlIsPubliclyReadableAction::run($quiet))->toBeTrue();

    foreach (['/llms.txt', '/llms-full.txt', '/agent/v1/navigation'] as $list) {
        expect($this->get($domain . $list)->assertOk()->getContent())
            ->toContain('Open day')
            ->not->toContain('Quiet supper')
            ->not->toContain('quiet-supper');
    }
});

it('leaves a record out of a list that holds only addresses', function (): void {
    ['domain' => $domain, 'listed' => $listed, 'quiet' => $quiet] = siteWithAPageOutOfLists();
    keepOutOfLists([$quiet->pageable_id]);
    app()->instance(AgentPageSearch::class, new readonly class($listed->fullUrl(), $quiet->fullUrl()) implements AgentPageSearch
    {
        public function __construct(private string $listed, private string $quiet) {}

        public function search(string $query, int $siteId, ?int $languageId, int $page = 1): LengthAwarePaginatorContract
        {
            return new LengthAwarePaginator([
                new AgentSearchResultData($this->quiet . '/?from=search', 'Quiet supper', 'Bring a coat.'),
                new AgentSearchResultData($this->listed, 'Open day', 'Bring a coat.'),
            ], 2, 10, $page);
        }
    });

    $this->getJson($domain . '/agent/v1/search?q=coat')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Open day');
});

it('knows an address below a record as the record, and a page of its own there as that page', function (): void {
    ['site' => $site, 'listed' => $listed, 'quiet' => $quiet] = siteWithAPageOutOfLists();
    $below = Page::factory()->site($site)->withTranslations(data: ['title' => 'Menu'], slug: 'menu')->published()
        ->createOne(['parent_id' => $quiet->pageable_id, 'meta' => null])
        ->pageUrls()->whereNull('type')->firstOrFail();
    keepOutOfLists([$quiet->pageable_id]);
    $asked = static fn (string $url): PublicPageReadCandidateData => new PublicPageReadCandidateData(url: $url, siteId: $site->id);

    expect(resolve(PublicPageReadEligibilityRegistry::class)->allowsMany([
        $asked($quiet->fullUrl() . '/2027-05-01'),
        $asked($listed->fullUrl() . '/2027-05-01'),
        $asked($below->fullUrl()),
        $asked($below->fullUrl() . '/2027-05-01'),
    ]))->toBe([false, true, true, true]);
});

it('reads nothing more for a list of pages, next and previous when only another type can stay out', function (): void {
    ['site' => $site, 'listed' => $listed] = siteWithAPageOutOfLists();
    Page::query()->findOrFail($listed->pageable_id)->blueprint()->firstOrFail()->update(['meta' => ['listable' => true, 'with_next_prev' => true]]);
    $count = static function (Closure $read): int {
        $read();
        app()->forgetInstance(PublicReadRequestMemo::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();

        return count(DB::getQueryLog());
    };
    $list = static fn (): mixed => PageLoader::list(new PageListingRequestData(language: $site->language, site: $site, useCache: false));
    $next = static fn (): mixed => PageLoader::getNextPage(Page::query()->findOrFail($listed->pageable_id), $site, $site->language);
    expect($next())->toBeInstanceOf(Page::class);
    $before = [$count($list), $count($next)];

    keepOutOfLists([], type: 'recipe');

    expect([$count($list), $count($next)])->toBe($before);
});

it('asks once for a whole list, and only about records of its own type', function (): void {
    ['listed' => $listed, 'quiet' => $quiet] = siteWithAPageOutOfLists();
    $records = keepOutOfLists([$quiet->pageable_id]);
    $candidate = static fn (PageUrl $url, string $type): PublicPageReadCandidateData => new PublicPageReadCandidateData(
        url: $url->fullUrl(),
        siteId: $url->site_id,
        pageableType: $type,
        pageableId: $url->pageable_id,
    );

    expect(resolve(PublicPageReadEligibilityRegistry::class)->allowsMany([
        $candidate($listed, 'page'), $candidate($quiet, 'page'), $candidate($quiet, 'recipe'),
    ]))->toBe([true, false, true])
        ->and($records->asked)->toBe([[$listed->pageable_id, $quiet->pageable_id]]);
});

it('lists no record of a type whose answer cannot be read, and still opens it', function (): void {
    ['domain' => $domain, 'quiet' => $quiet] = siteWithAPageOutOfLists();
    keepOutOfLists([], fails: true);

    expect($this->get($domain . '/llms.txt')->assertOk()->getContent())->not->toContain('Quiet supper');
    $this->get($quiet->fullUrl())->assertOk();
});

it('lists every record when no package keeps any out', function (): void {
    ['domain' => $domain] = siteWithAPageOutOfLists();

    expect($this->get($domain . '/llms.txt')->assertOk()->getContent())->toContain('Open day')->toContain('Quiet supper');
});
