<?php

declare(strict_types=1);

use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\Actions\CompareWithPreviousVersionAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Illuminate\Support\Facades\Event;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

it('reads only a few versions from the database, however long the history is', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $page->load(['translations', 'pageUrls'])->save();
    foreach (range(1, 20) as $number) {
        $page->forceFill(['name' => 'Name ' . $number])->save();
    }

    $service = resolve(RollbackService::class);
    $versions = $service->currentVersion($page->uuid);
    $read = 0;
    Event::listen('eloquent.retrieved: *', function (string $event, array $models) use (&$read): void {
        $read += $models[0] instanceof EloquentStoredEvent ? 1 : 0;
    });

    expect($versions)->toBeGreaterThanOrEqual(20)
        ->and($service->isRecorded($page))->toBeTrue()
        ->and($service->targetStateAt($page->uuid, $versions)['attributes']['name'])->toBe('Name 20')
        ->and($read)->toBeGreaterThan(0)->toBeLessThan($versions);
});

it('does not name a visit to an address as a change', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $redirect = PageUrl::factory()->page($page)->type(UrlTypeEnum::Redirect)->createOne(['site_id' => $page->site_id, 'language_id' => $page->site->language_id, 'url' => '/about-us']);
    $save = static fn (string $name): bool => $page->refresh()->load(['translations', 'pageUrls'])->forceFill(['name' => $name])->save();
    $save('About');
    $version = resolve(RollbackService::class)->currentVersion($page->uuid);
    $redirect->forceFill(['hit_count' => 3, 'last_hit_at' => now()])->saveQuietly();

    expect(BuildRollbackPreviewAction::run($page->refresh(), $version)->fields)->toBe([]);

    $save('About us');
    expect(array_column(CompareWithPreviousVersionAction::run($page, $version + 1)->fields, 'path'))->toBe(['attributes']);
});
