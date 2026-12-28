<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Frontend\Data\FrontendWork;
use Capell\Frontend\Support\Kernel\Steps\LayoutResolverStep;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Http\Request;

it('resolves layout from page then site then default', function (): void {
    Layout::factory()->default()->create();

    $pageLayout = new Layout(['key' => 'page-layout']);
    $siteLayout = new Layout(['key' => 'site-layout']);
    $page = (new Page)->setRelation('layout', $pageLayout);
    $site = (new Site)->setRelation('layout', $siteLayout);
    $resolvedKey = static function (FrontendState $state): string {
        $work = new FrontendWork(Request::create('/'), $state);

        return resolve(LayoutResolverStep::class)->handle($work, fn (FrontendWork $work): FrontendWork => $work)->state->layout()->key;
    };

    expect($resolvedKey((new FrontendState)->withSite($site)->withPage($page)))->toBe('page-layout')
        ->and($resolvedKey((new FrontendState)->withSite($site)->withPage(new Page)))->toBe('site-layout')
        ->and($resolvedKey(new FrontendState))->toBe(config('capell-frontend.default_layout', 'default'));
});
