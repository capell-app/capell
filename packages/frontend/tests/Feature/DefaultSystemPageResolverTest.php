<?php

declare(strict_types=1);

use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Frontend\Actions\ResolveSystemPageAction;
use Capell\Frontend\Settings\FrontendSettings;
use Illuminate\Support\Facades\DB;

it('auto creates a missing 404 page when configured', function (): void {
    config()->set('capell-frontend.system_pages.auto_create_missing', true);

    $language = Language::factory()->createOne();
    $site = Site::factory()
        ->recycle($language)
        ->withTranslations()
        ->create();

    $page = expectPresent(ResolveSystemPageAction::run(PageTypeEnum::NotFound->value, $site, $language));

    expect($page)->toBeInstanceOf(Page::class)
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeTrue()
        ->and(PageUrl::query()->where('pageable_id', $page->getKey())->where('url', '/not-found')->exists())->toBeTrue();
});

it('does not auto create a missing 404 page when disabled by config', function (): void {
    config()->set('capell-frontend.system_pages.auto_create_missing', false);

    $language = Language::factory()->createOne();
    $site = Site::factory()
        ->recycle($language)
        ->withTranslations()
        ->create();

    expect(ResolveSystemPageAction::run(PageTypeEnum::NotFound->value, $site, $language))->toBeNull()
        ->and(Page::query()->count())->toBe(0);
});

it('always serves Capell error and maintenance pages, with no setting to turn them off', function (string $type): void {
    // custom_error_page_enabled and custom_maintenance_page_enabled were deleted (CAP-5148);
    // a stale stored false must not switch the pages off.
    expect(property_exists(FrontendSettings::class, 'custom_error_page_enabled'))->toBeFalse()
        ->and(property_exists(FrontendSettings::class, 'custom_maintenance_page_enabled'))->toBeFalse();

    foreach (['custom_error_page_enabled', 'custom_maintenance_page_enabled'] as $retired) {
        DB::table('settings')->updateOrInsert(
            ['group' => 'frontend', 'name' => $retired],
            ['locked' => false, 'payload' => json_encode(false)],
        );
    }

    $language = Language::factory()->createOne();
    $site = Site::factory()
        ->recycle($language)
        ->withTranslations()
        ->create();

    expect(ResolveSystemPageAction::run($type, $site, $language))->toBeInstanceOf(Page::class);
})->with([
    'not found' => [PageTypeEnum::NotFound->value],
    'maintenance' => [PageTypeEnum::Maintenance->value],
]);
