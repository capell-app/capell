<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Actions\GenerateAllErrorPageCachesAction;
use Capell\Frontend\Actions\RegenerateSiteErrorPagesAction;
use Illuminate\Support\Facades\Artisan;

it('returns zero when there are no enabled sites to generate', function (): void {
    expect(GenerateAllErrorPageCachesAction::run())->toBe(0);
});

it('makes the error page of a site and draws it in two calls, as the installer does', function (): void {
    $site = SiteDomain::factory()->state(['language_id' => Language::factory()->english()->create()->id])->create()->site;
    $drawn = [];
    RegenerateSiteErrorPagesAction::shouldRun()->andReturnUsing(static function (int $siteId) use (&$drawn): void {
        $drawn[] = $siteId;
    });
    $errorPages = static fn (): int => Page::query()->withoutGlobalScopes()->where('site_id', $site->id)->get()->filter->isErrorPage()->count();
    $before = $errorPages();
    $drawn = [];

    Artisan::call('capell:generate-error-pages', ['--records-only' => true]);

    expect($before)->toBe(0)
        ->and($errorPages())->toBe(1)
        ->and($drawn)->toBe([]);

    Artisan::call('capell:generate-error-pages', ['--after-build' => true]);

    expect($errorPages())->toBe(1)
        ->and($drawn)->toBe([$site->id]);
});
