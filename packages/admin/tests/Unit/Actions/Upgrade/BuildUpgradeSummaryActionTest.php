<?php

declare(strict_types=1);

use Capell\Admin\Actions\Upgrade\BuildUpgradeSummaryAction;
use Capell\Admin\Actions\Upgrade\ReadLatestUpgradeSnapshotAction;
use Capell\Admin\Tests\Support\MarketplaceUpdateAdvisorySnapshotTable;
use Capell\Core\Actions\Upgrade\ResolveInstalledComposerVersionsAction;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure(truncate: true);
});

it('builds a current summary when no snapshot exists', function (): void {
    $summary = BuildUpgradeSummaryAction::run();

    expect($summary->maxVersionsBehind)->toBe(0)
        ->and($summary->navigationBadge)->toBeNull()
        ->and($summary->navigationBadgeColor)->toBe('success')
        ->and($summary->hasNotifications())->toBeFalse();
});

it('counts the furthest package releases behind', function (): void {
    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([
            [
                'notice_id' => 'capell-4-5-0',
                'composer_name' => 'capell-app/capell',
                'installed_version' => '4.2.0',
                'recommended_version' => '4.5.0',
                'severity' => 'low',
                'type' => 'feature',
            ],
            [
                'notice_id' => 'blog-1-5-0',
                'composer_name' => 'capell-app/blog',
                'installed_version' => '1.4.0',
                'recommended_version' => '1.5.0',
                'severity' => 'low',
                'type' => 'feature',
            ],
        ], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    config(['capell-admin.upgrades.danger_threshold' => 3]);

    $summary = BuildUpgradeSummaryAction::run();

    expect($summary->maxVersionsBehind)->toBe(3)
        ->and($summary->navigationBadge)->toBe('3 behind')
        ->and($summary->navigationBadgeColor)->toBe('danger')
        ->and($summary->updateCount)->toBe(2)
        ->and($summary->securityCount)->toBe(0)
        ->and($summary->hasNotifications())->toBeTrue();
});

it('uses danger colour for high security advisories even below threshold', function (): void {
    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([
            [
                'notice_id' => 'CAPELL-SA-2026-001',
                'type' => 'security',
                'severity' => 'high',
                'title' => 'Security patch available',
                'affected_packages' => [
                    [
                        'composer_name' => 'capell-app/capell',
                        'installed_version' => '4.2.0',
                        'fixed_version' => '4.3.0',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    config(['capell-admin.upgrades.danger_threshold' => 3]);

    $summary = BuildUpgradeSummaryAction::run();

    expect($summary->maxVersionsBehind)->toBe(1)
        ->and($summary->navigationBadge)->toBe('1 behind')
        ->and($summary->navigationBadgeColor)->toBe('danger')
        ->and($summary->securityCount)->toBe(1);
});

it('infers a major update when the payload omits its release type', function (): void {
    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([
            [
                'notice_id' => 'capell-5-0-0',
                'composer_name' => 'capell-app/capell',
                'installed_version' => '4.2.0',
                'recommended_version' => '5.0.0',
                'severity' => 'low',
            ],
        ], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $summary = BuildUpgradeSummaryAction::run();

    expect($summary->majorCount)->toBe(1)
        ->and($summary->featureCount)->toBe(0);
});

it('drops a stored notice once the site has the version it names', function (string $installed, int $notices): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => $installed]);
    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => '1.0.99',
        'updates' => json_encode([[
            'notice_id' => 'core-1-0-100',
            'composer_name' => 'capell-app/core',
            'installed_version' => '1.0.99',
            'recommended_version' => '1.0.100',
            'severity' => 'low',
            'type' => 'feature',
        ]], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(ReadLatestUpgradeSnapshotAction::run()->updates)->toHaveCount($notices)
        ->and(BuildUpgradeSummaryAction::run()->hasNotifications())->toBe($notices > 0);
})->with([
    'passed' => ['v1.0.105', 0],
    'reached' => ['1.0.100', 0],
    'still older' => ['v1.0.99', 1],
]);
