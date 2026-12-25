<?php

declare(strict_types=1);

use Capell\Core\Contracts\PublicRead\EvaluatesPageReadsForVisitor;
use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Data\PublicPageRenderData;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Capell\Frontend\Support\Loader\PageLoader;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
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

it('never stores for others the list made on a page that is itself closed', function (): void {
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

/**
 * A rule with areas, which can answer for the visitor who is asking.
 *
 * @param  array<int, string>  $areaOf  page id => area
 */
function visitorAreaRule(array $areaOf, bool $fails = false): PublicPageReadEligibility&EvaluatesPageReadsForVisitor
{
    $rule = new class($areaOf, $fails) implements EvaluatesPageReadsForVisitor, PublicPageReadEligibility
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public int $asked = 0;

        /** @param array<int, string> $areaOf */
        public function __construct(private readonly array $areaOf, private readonly bool $fails) {}

        public function key(): string
        {
            return 'test-areas';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return ! isset($this->areaOf[(int) $candidate->pageableId]);
        }

        public function areReadableBy(Request $visitor, array $candidates): array
        {
            $this->asked++;
            throw_if($this->fails, RuntimeException::class, 'The rule cannot be read.');
            $areas = (array) $visitor->attributes->get('test.areas', []);

            return array_map(fn (PublicPageReadCandidateData $candidate): bool => $this->isPubliclyReadable($candidate)
                || in_array($this->areaOf[(int) $candidate->pageableId], $areas, true), $candidates);
        }
    };
    resolve(PublicPageReadEligibilityRegistry::class)->register($rule);

    return $rule;
}

/** @param list<string> $areas the areas the visitor may enter */
function showListsOnPage(Page $page, array $areas): void
{
    app()->forgetScopedInstances();
    request()->attributes->set('test.areas', $areas);
    $page->setRelation('pageUrl', PageUrl::query()->where('pageable_id', $page->id)->whereNull('type')->firstOrFail());
    resolve(FrontendState::class)->withPage($page);
}

it('has the lists on a closed page follow the same access check as the page', function (): void {
    $parent = readableListPage('Second parent', 1);
    [$one, $two, $three] = array_map(
        static fn (array $step): Page => readableListPage($step[0], $step[1], ['parent_id' => $parent->id]),
        [['First one', 1], ['Second two', 2], ['First three', 3]],
    );
    $open = readableListPage('Open', 9);
    visitorAreaRule([$parent->id => 'second', $one->id => 'first', $two->id => 'second', $three->id => 'first']);
    $language = $this->site->language;
    $seen = static fn (): array => [
        'list' => readableListNames(useCache: true),
        'next' => PageLoader::getNextPage($one, test()->site, $language)?->getKey(),
        'previous' => PageLoader::getPreviousPage($three, test()->site, $language)?->getKey(),
        'trail' => PageLoader::getPageAncestors($one, $language, test()->site)?->modelKeys() ?? [],
    ];
    $both = ['list' => ['First one', 'First three', 'Open', 'Second parent', 'Second two'], 'next' => $two->id, 'previous' => $two->id, 'trail' => [$parent->id]];
    $first = ['list' => ['First one', 'First three', 'Open'], 'next' => $three->id, 'previous' => $one->id, 'trail' => []];

    // One visitor after the other, on the same page: neither gets the list of the other.
    foreach ([[['first', 'second'], $both], [['first'], $first], [['first', 'second'], $both]] as [$areas, $expected]) {
        showListsOnPage($one, $areas);
        expect($seen())->toBe($expected);
    }

    // The same visitor on an open page: the list everybody gets.
    showListsOnPage($open, ['first', 'second']);
    expect(readableListNames(useCache: true))->toBe(['Open']);
});

it('has the parent, the children and the count of a card on a closed page follow that check too', function (): void {
    $members = readableListPage('First', 1);
    $parent = readableListPage('Open parent', 2);
    readableListPage('First child', 3, ['parent_id' => $parent->id]);
    $other = readableListPage('Second child', 4, ['parent_id' => $parent->id]);
    readableListPage('Below the second child', 5, ['parent_id' => $other->id]);
    visitorAreaRule([$members->id => 'first', $other->id => 'second']);
    showListsOnPage($members, ['first']);

    $cards = collect(PageLoader::list(readableListRequest(withParent: true, withChildren: true, withChildrenCount: true))->all())
        ->mapWithKeys(static fn (Page $page): array => [(string) $page->translation?->title => [
            'parent' => $page->parent?->id,
            'children' => $page->children->count(),
            'counted' => $page->getAttribute('children_count'),
        ]])->sortKeys()->all();

    expect($cards)->toBe([
        'Below the second child' => ['parent' => null, 'children' => 0, 'counted' => 0],
        'First' => ['parent' => null, 'children' => 0, 'counted' => 0],
        'First child' => ['parent' => $parent->id, 'children' => 0, 'counted' => 0],
        'Open parent' => ['parent' => null, 'children' => 1, 'counted' => 1],
    ]);
});

it('names no page in a list on a closed page while its rule cannot be read', function (): void {
    $members = readableListPage('First', 1);
    readableListPage('Open', 2);
    visitorAreaRule([$members->id => 'first'], fails: true);
    showListsOnPage($members, ['first']);

    expect(readableListNames())->toBe([]);
});

it('asks a rule that cannot answer for one visitor as for everybody, in a list on a closed page', function (): void {
    $members = readableListPage('First', 1);
    $other = readableListPage('Kept by another rule', 2);
    readableListPage('Open', 3);
    $this->rule->closed = [$other->id];
    visitorAreaRule([$members->id => 'first']);
    showListsOnPage($members, ['first']);

    expect(readableListNames())->toBe(['First', 'Open']);
});

it('keeps no render data of a closed page for the next visitor, and keeps that of an open page', function (): void {
    config(['capell-frontend.public_render_data_cache' => true]);
    $members = readableListPage('First', 1);
    $other = readableListPage('Second', 2);
    $open = readableListPage('Open', 3);
    visitorAreaRule([$members->id => 'first', $other->id => 'second']);
    $runtime = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    // A payload that holds a list of pages, as an extension can build one.
    $visit = static function (Page $page, array $areas) use ($runtime): array {
        showListsOnPage($page, $areas);

        return resolve(PublicPageRenderDataCache::class)->remember(
            new FrontendRenderContextData(page: $page, site: test()->site, language: test()->site->language, layout: null, theme: null, runtimeManifest: $runtime),
            static fn (): PublicPageRenderData => new PublicPageRenderData(
                layoutGraph: null,
                runtimeManifest: $runtime,
                resourcePlan: new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty')),
                surrogateKeys: [...readableListNames(), ...array_map(static fn (string $area): string => 'made for ' . $area, $areas)],
            ),
        )->surrogateKeys;
    };

    expect($visit($members, ['first', 'second']))->toContain('Second')
        ->and($visit($members, ['first']))->toBe(['First', 'Open', 'made for first'])
        ->and($visit($open, ['first', 'second']))->toBe(['Open', 'made for first', 'made for second'])
        ->and($visit($open, []))->toBe(['Open', 'made for first', 'made for second']);
});

it('asks once for a list on a closed page, however many pages it holds', function (): void {
    $members = readableListPage('First', 1);
    foreach (range(2, 40) as $number) {
        readableListPage('Page ' . $number, $number);
    }

    $rule = visitorAreaRule([$members->id => 'first']);
    showListsOnPage($members, ['first']);

    expect(readableListNames(useCache: false))->toHaveCount(40)
        ->and($rule->asked)->toBe(1);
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
