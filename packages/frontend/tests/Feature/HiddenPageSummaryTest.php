<?php

declare(strict_types=1);

use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Support\Loader\PageLoader;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

const SUMMARY_FROM_BODY = 'Only the body says this';

beforeEach(function (): void {
    config(['cache.default' => 'array', 'capell.disable_cache' => false]);
    Cache::flush();
    $this->language = Language::factory()->createOne();
    $this->site = Site::factory()->language($this->language)->withTranslations($this->language)->createOne();
    $this->visible = Layout::factory()->createOne(['containers' => ['main' => ['meta' => ['hidden' => false]]]]);
    $this->hidden = Layout::factory()->createOne(['containers' => ['main' => ['meta' => ['hidden' => true]]]]);
    $this->blueprint = Blueprint::factory()->page()->createOne(['meta' => ['with_next_prev' => true, 'listable' => true]]);
    $this->rule = new class implements HidesPublicPageText
    {
        /** @var list<list<int>> the pages each call asked about */
        public array $asked = [];

        public function key(): string
        {
            return 'test';
        }

        public function hidesPublicPageText(array $pages): array
        {
            $this->asked[] = array_map(static fn (Page $page): int => $page->id, $pages);

            return array_map(static fn (Page $page): bool => data_get($page->layout, 'containers.main.meta.hidden') === true, $pages);
        }
    };
    resolve(PublicPageTextRegistry::class)->register($this->rule);
});

function summaryTestPage(Layout $layout, string $title, int $order, ?string $typed = null): Page
{
    return Page::factory()
        ->site(test()->site)
        ->type(test()->blueprint)
        ->published()
        ->withTranslations(test()->language, [
            'title' => $title,
            'content' => '<p>' . SUMMARY_FROM_BODY . '</p>',
            'meta' => array_filter(['slug' => str($title)->slug()->toString(), 'summary' => $typed]),
        ])
        ->createOne(['layout_id' => $layout->id, 'order' => $order]);
}

/** @return list<Page> */
function summaryTestList(): array
{
    return array_values(PageLoader::list(new PageListingRequestData(language: test()->language, site: test()->site))
        ->whereInstanceOf(Page::class)->sortBy('order')->all());
}

function summaryTestRender(string $component, Page $page): string
{
    return Blade::render($component, ['page' => $page]);
}

dataset('single cards', [
    'card in a list' => ['<x-capell::page.results :results="collect([$page])" component-item="capell.asset.card" />'],
    'tile' => ['<x-capell::page.asset :asset="$page" :loop="null" component-item="capell.asset.tile" :with-summary="true" />'],
    'next page link' => ['<x-capell::page.neighbor-link :neighbor-page="$page" neighbor="next" :with-summary="true" />'],
]);

it('leaves the text of a hidden section out of a card or link', function (string $component): void {
    summaryTestPage($this->hidden, 'Hidden', 1);
    summaryTestPage($this->hidden, 'Typed', 2, 'Somebody typed this');
    summaryTestPage($this->visible, 'Shown', 3);
    [$hidden, $typed, $shown] = summaryTestList();

    expect(summaryTestRender($component, $hidden))->toContain('Hidden')->not->toContain(SUMMARY_FROM_BODY)
        ->and(summaryTestRender($component, $typed))->toContain('Somebody typed this')->not->toContain(SUMMARY_FROM_BODY)
        ->and(summaryTestRender($component, $shown))->toContain(SUMMARY_FROM_BODY);
})->with('single cards');

it('asks once for a whole list of results and queries nothing while they render', function (): void {
    $pages = [
        summaryTestPage($this->hidden, 'Hidden', 1),
        summaryTestPage($this->hidden, 'Typed', 2, 'Somebody typed this'),
        summaryTestPage($this->visible, 'Shown', 3),
    ];
    $results = collect(summaryTestList());
    $this->rule->asked = [];
    DB::enableQueryLog();

    $html = Blade::render('<x-capell::page.results :$results component-item="capell.asset.card" />', ['results' => $results]);

    expect(DB::getQueryLog())->toBe([])
        ->and($this->rule->asked)->toBe([array_column($pages, 'id')])
        ->and($html)->toContain('Hidden')->toContain('Somebody typed this')
        ->and(substr_count($html, SUMMARY_FROM_BODY))->toBe(1);
});

it('asks about a list while it loads, when a package may still query', function (bool $paginated): void {
    $pages = [summaryTestPage($this->hidden, 'One', 1), summaryTestPage($this->visible, 'Two', 2)];

    PageLoader::list(new PageListingRequestData(language: $this->language, site: $this->site, withPagination: $paginated));

    expect($this->rule->asked)->toHaveCount(1)
        ->and($this->rule->asked[0])->toEqualCanonicalizing(array_column($pages, 'id'));
})->with(['a list' => false, 'one page of a list' => true]);

it('asks about the next and previous page while they load', function (): void {
    $first = summaryTestPage($this->visible, 'First', 1);
    $second = summaryTestPage($this->hidden, 'Second', 2);

    PageLoader::getNextPage($first, $this->site, $this->language);
    PageLoader::getPreviousPage($second, $this->site, $this->language);

    expect($this->rule->asked)->toBe([[$second->id], [$first->id]]);
});

it('shows only a typed summary when the layout was not loaded', function (string $component): void {
    $page = summaryTestPage($this->visible, 'Unloaded', 1);
    $typed = summaryTestPage($this->visible, 'Typed', 2, 'Somebody typed this');
    $load = static fn (Page $page): Page => Page::query()->with(['translation', 'pageUrl.siteDomain'])->findOrFail($page->id);
    [$page, $typed] = [$load($page), $load($typed)];
    DB::enableQueryLog();

    $withheld = summaryTestRender($component, $page);
    $shown = summaryTestRender($component, $typed);

    expect(DB::getQueryLog())->toBe([])
        ->and($withheld)->toContain('Unloaded')->not->toContain(SUMMARY_FROM_BODY)
        ->and($shown)->toContain('Somebody typed this');
})->with('single cards');

it('loads the layout with pages an editor picked', function (): void {
    $page = summaryTestPage($this->hidden, 'Picked', 1);

    $picked = Page::query()->with(Page::getMorphRelations($this->language))->findOrFail($page->id);

    expect($picked->relationLoaded('layout'))->toBeTrue();
});

it('refreshes stored lists and links when a section is hidden or shown', function (): void {
    $first = summaryTestPage($this->visible, 'First', 1);
    $second = summaryTestPage($this->visible, 'Second', 2);
    $link = '<x-capell::page.neighbor-link :neighbor-page="$page" neighbor="next" :with-summary="true" />';
    $card = '<x-capell::page.results :results="collect([$page])" component-item="capell.asset.card" />';
    $shows = function () use ($first, $link, $card): array {
        // A later request reads the stored copies, not what this one kept in memory.
        app()->forgetScopedInstances();

        return [
            str_contains(summaryTestRender($link, expectPresent(PageLoader::getNextPage($first, $this->site, $this->language))), SUMMARY_FROM_BODY),
            str_contains(summaryTestRender($card, summaryTestList()[1]), SUMMARY_FROM_BODY),
        ];
    };

    expect($shows())->toBe([true, true]);
    $this->visible->update(['containers' => ['main' => ['meta' => ['hidden' => true]]]]);
    expect($shows())->toBe([false, false]);
    $this->visible->update(['containers' => ['main' => ['meta' => ['hidden' => false]]]]);
    expect($shows())->toBe([true, true]);
    $second->update(['layout_id' => $this->hidden->id]);
    expect($shows())->toBe([false, false]);
});
