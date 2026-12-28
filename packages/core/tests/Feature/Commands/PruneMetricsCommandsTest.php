<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RecordActivitySourceAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Carbon\CarbonImmutable;

it('counts the expired activity in pretend mode and removes none of it', function (): void {
    $site = Site::factory()->createOne();
    resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '42', CarbonImmutable::now('UTC')->subDays(5));

    artisanCommand('capell:activity:prune', ['--days' => '1', '--pretend' => true])
        ->expectsOutputToContain('1 ')
        ->assertSuccessful()
        ->run();

    expect(ActivityBucket::query()->count())->toBe(1);
});

it('removes expired daily metrics, but not in pretend mode', function (): void {
    // The activity held from before this release is settled, as it is after the first rollup.
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    $site = Site::factory()->createOne();
    resolve(RecordActivitySourceAction::class)->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'old.example', CarbonImmutable::now('UTC')->subDays(40));

    artisanCommand('capell:metrics:prune', ['--days' => '30', '--pretend' => true])->assertSuccessful()->run();
    expect(ActivitySourceDay::query()->count())->toBe(1);

    artisanCommand('capell:metrics:prune', ['--days' => '30'])->assertSuccessful()->run();
    expect(ActivitySourceDay::query()->count())->toBe(0);
});
