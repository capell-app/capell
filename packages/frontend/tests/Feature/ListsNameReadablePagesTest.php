<?php

declare(strict_types=1);

use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Support\Loader\PageLoader;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config(['cache.default' => 'array', 'capell.disable_cache' => false]);
    Cache::flush();
    $this->site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->createOne();
    $this->blueprint = Blueprint::factory()->page()->createOne(['meta' => ['listable' => true, 'with_next_prev' => true]]);
    $this->rule = new class implements PublicPageReadEligibility
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        /** @var list<int> */
        public array $closed = [];

        public function key(): string
        {
            return 'test-closed-pages';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return ! in_array((int) $candidate->pageableId, $this->closed, true);
        }
    };
    resolve(PublicPageReadEligibilityRegistry::class)->register($this->rule);
});

/** @param array<string, mixed> $attributes */
function readableListPage(string $title, int $order, array $attributes = []): Page
{
    return Page::factory()->site(test()->site)->type(test()->blueprint)->published()
        ->withTranslations(data: ['title' => $title], slug: str($title)->slug()->toString())
        ->createOne(['order' => $order, 'meta' => null, ...$attributes]);
}

function readableListRequest(mixed ...$with): PageListingRequestData
{
    return new PageListingRequestData(...['language' => test()->site->language, 'site' => test()->site, ...$with]);
}

/** @return list<string> */
function readableListNames(mixed ...$with): array
{
    return array_values(collect(PageLoader::list(readableListRequest(...$with))->all())
        ->map(static fn (Page $page): string => (string) $page->translation?->title)->sort()->all());
}

it('fills a list with pages everybody can open, stored or not', function (bool $useCache): void {
    $pages = array_map(static fn (int $number): Page => readableListPage('Page ' . $number, $number), range(1, 5));
    $this->rule->closed = [$pages[0]->id, $pages[2]->id];

    expect(readableListNames(useCache: $useCache))->toBe(['Page 2', 'Page 4', 'Page 5'])
        ->and(readableListNames(useCache: $useCache, limit: 3))->toBe(['Page 2', 'Page 4', 'Page 5']);

    $first = PageLoader::list(readableListRequest(useCache: $useCache, limit: 2, withPagination: true));
    $second = PageLoader::list(readableListRequest(useCache: $useCache, limit: 2, withPagination: true, paginationPage: 2));
    assert($first instanceof LengthAwarePaginator && $second instanceof LengthAwarePaginator);

    expect([$first->total(), $first->lastPage(), count($first->items()), count($second->items())])->toBe([3, 2, 2, 1]);
})->with(['stored' => [true], 'made anew' => [false]]);

it('reaches every page of a list with page numbers after a short list of the same pages was stored', function (): void {
    foreach (range(1, 5) as $number) {
        readableListPage('Page ' . $number, $number);
    }

    expect(readableListNames(useCache: true, limit: 2))->toHaveCount(2);

    $paged = PageLoader::list(readableListRequest(useCache: true, limit: 2, withPagination: true));
    assert($paged instanceof LengthAwarePaginator);

    expect([$paged->total(), $paged->lastPage()])->toBe([5, 3])
        ->and(readableListNames(useCache: true, limit: 2))->toHaveCount(2);
});

it('shows no closed page as a parent or a child of a card, and does not count it', function (): void {
    $parent = readableListPage('Open parent', 1);
    readableListPage('Open child', 2, ['parent_id' => $parent->id]);
    $closed = readableListPage('Closed child', 3, ['parent_id' => $parent->id]);
    readableListPage('Below the closed one', 4, ['parent_id' => $closed->id]);
    $this->rule->closed = [$closed->id];

    $cards = collect(PageLoader::list(readableListRequest(withParent: true, withChildren: true, withChildrenCount: true))->all())
        ->mapWithKeys(static fn (Page $page): array => [(string) $page->translation?->title => [
            'parent' => $page->parent?->id,
            'children' => $page->children->count(),
            'counted' => $page->getAttribute('children_count'),
        ]])->sortKeys()->all();

    expect($cards)->toBe([
        'Below the closed one' => ['parent' => null, 'children' => 0, 'counted' => 0],
        'Open child' => ['parent' => $parent->id, 'children' => 0, 'counted' => 0],
        'Open parent' => ['parent' => null, 'children' => 1, 'counted' => 1],
    ]);
});

it('passes over a closed page in next, previous and the way back up', function (): void {
    $parent = readableListPage('Parent', 1);
    $closedParent = readableListPage('Closed parent', 2, ['parent_id' => $parent->id]);
    [$one, $two, $three] = array_map(
        static fn (int $number): Page => readableListPage('Step ' . $number, $number, ['parent_id' => $closedParent->id]),
        [1, 2, 3],
    );
    $this->rule->closed = [$two->id, $closedParent->id];
    $language = $this->site->language;

    expect(PageLoader::getNextPage($one, $this->site, $language)?->getKey())->toBe($three->id)
        ->and(PageLoader::getPreviousPage($three, $this->site, $language)?->getKey())->toBe($one->id)
        ->and(PageLoader::getPageAncestors($one, $language, $this->site)?->modelKeys())->toBe([$parent->id]);
});

it('keeps the whole list on a page that is itself closed, and never stores that list for others', function (): void {
    $index = readableListPage('Members', 1);
    $member = readableListPage('Members only', 2);
    readableListPage('Open', 3);
    $this->rule->closed = [$index->id, $member->id];

    $index->setRelation('pageUrl', PageUrl::query()->where('pageable_id', $index->id)->whereNull('type')->firstOrFail());
    $state = resolve(FrontendState::class);
    $state->withPage($index);

    expect(readableListNames())->toContain('Members only', 'Open');

    app()->forgetScopedInstances();
    expect(readableListNames())->toBe(['Open']);
});

it('asks once for a whole list, however many pages it holds', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        PageLoader::list(readableListRequest(useCache: false));

        return count(DB::getQueryLog());
    };
    foreach (range(1, 2) as $number) {
        readableListPage('Page ' . $number, $number);
    }

    $count();
    $few = $count();
    foreach (range(3, 50) as $number) {
        readableListPage('Page ' . $number, $number);
    }

    expect($count())->toBe($few);
});
