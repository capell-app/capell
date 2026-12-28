<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Data\FrontendWork;
use Capell\Frontend\Support\Kernel\Steps\ThemeResolverStep;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Http\Request;

it('resolves theme from page then site then default', function (): void {
    Theme::factory()->default()->create();

    $pageTheme = new Theme(['key' => 'page-theme']);
    $siteTheme = new Theme(['key' => 'site-theme']);
    $page = (new Page)->setRelation('layout', (new Layout)->setRelation('theme', $pageTheme));
    $site = (new Site)->setRelation('theme', $siteTheme);
    $resolvedKey = static function (FrontendState $state): string {
        $work = new FrontendWork(Request::create('/'), $state);

        return resolve(ThemeResolverStep::class)->handle($work, fn (FrontendWork $work): FrontendWork => $work)->state->theme()->key;
    };

    expect($resolvedKey((new FrontendState)->withSite($site)->withPage($page)))->toBe('page-theme')
        ->and($resolvedKey((new FrontendState)->withSite($site)->withPage(new Page)))->toBe('site-theme')
        ->and($resolvedKey(new FrontendState))->toBe(config('capell-frontend.foundation_theme', 'default'));
});
