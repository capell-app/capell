<?php

declare(strict_types=1);

use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Capell\Frontend\Support\Cache\PublicUrlMissCache;

it('forgets that an address was not found when a restore puts its page back on the site', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay()]);
    defer()->invoke();
    RecordPageVersionAction::run($page->refresh(), PageVersionSource::Edit);
    $version = resolve(RollbackService::class)->currentVersion($page->uuid);
    $page->update(['visible_from' => now()->addYears(100)]);
    defer()->invoke();
    RecordPageVersionAction::run($page->refresh(), PageVersionSource::Edit);
    PublicUrlMissCache::rememberMiss($page->site, $page->site->language, '/gala');

    ApplyRollbackAction::run($page->refresh(), $version, restoreDates: true);
    defer()->invoke();

    expect(PublicUrlMissCache::knowsMiss($page->site, $page->site->language, '/gala'))->toBeFalse();
});
