<?php

declare(strict_types=1);

use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\Actions\CompareWithPreviousVersionAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

it('asks the database for a few versions at a time, however long the history is', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $page->load(['translations', 'pageUrls'])->save();
    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'stored_events')) {
            $reads[] = $query->sql;
        }
    });

    $service = resolve(RollbackService::class);

    expect($service->isRecorded($page))->toBeTrue()
        ->and($service->targetStateAt($page->uuid, 1))->toHaveKey('translations')
        ->and($reads)->toHaveCount(2)->each->toContain('limit 5');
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
