<?php

declare(strict_types=1);

use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Enums\Reports\ReportFindingCategory;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Admin\Support\Reports\ReportFindingStore;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function reportFinding(ReportFindingSeverity $severity, string $title, ?string $id = null): ReportFindingData
{
    return new ReportFindingData(
        severity: $severity,
        title: $title,
        description: 'Description of ' . $title,
        recordLabel: 'Record',
        actionLabel: 'Open',
        url: '/admin/pages/1',
        id: $id,
        remediation: 'Fix it',
        evidence: ['page' => 1],
    );
}

it('replaces only the slice a report owns', function (): void {
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PublishingReadiness, 1, [reportFinding(ReportFindingSeverity::Critical, 'Old publishing', 'p-1')]);
    $store->replace(ReportFindingCategory::AccessibilityReadiness, 1, [reportFinding(ReportFindingSeverity::Warning, 'Alt text', 'a-1')]);

    $store->replace(ReportFindingCategory::PublishingReadiness, 1, [reportFinding(ReportFindingSeverity::Critical, 'New publishing', 'p-2')]);

    expect(array_map(fn (ReportFindingData $f): string => $f->title, $store->slice(ReportFindingCategory::PublishingReadiness, 1)))->toBe(['New publishing'])
        ->and(array_map(fn (ReportFindingData $f): string => $f->title, $store->slice(ReportFindingCategory::AccessibilityReadiness, 1)))->toBe(['Alt text']);
});

it('keeps another site’s slice when one site is replaced', function (): void {
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PublishingReadiness, 1, [reportFinding(ReportFindingSeverity::Critical, 'Site one')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, 2, [reportFinding(ReportFindingSeverity::Critical, 'Site two')]);

    $store->replace(ReportFindingCategory::PublishingReadiness, 1, []);

    expect($store->slice(ReportFindingCategory::PublishingReadiness, 1))->toBe([])
        ->and($store->slice(ReportFindingCategory::PublishingReadiness, 2))->toHaveCount(1);
});

it('feeds the attention list from every slice, most severe first, without info findings', function (): void {
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::AccessibilityReadiness, 1, [
        reportFinding(ReportFindingSeverity::Info, 'Just so you know'),
        reportFinding(ReportFindingSeverity::Warning, 'Missing alt text'),
    ]);
    $store->replace(ReportFindingCategory::PublishingReadiness, 1, [reportFinding(ReportFindingSeverity::Critical, 'Page cannot publish')]);

    $titles = array_map(fn (ReportFindingData $f): string => $f->title, $store->needingAttention(null, 10));

    expect($titles)->toBe(['Page cannot publish', 'Missing alt text']);
});

it('limits the attention list to the sites a person may see', function (): void {
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PublishingReadiness, 1, [reportFinding(ReportFindingSeverity::Critical, 'Visible')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, 2, [reportFinding(ReportFindingSeverity::Critical, 'Hidden')]);

    expect(array_map(fn (ReportFindingData $f): string => $f->title, $store->needingAttention([1], 10)))->toBe(['Visible']);
});

it('round-trips every field and the evidence', function (): void {
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PageSetup, null, [reportFinding(ReportFindingSeverity::Critical, 'Setup', 'page-setup-9')]);

    $finding = $store->slice(ReportFindingCategory::PageSetup)[0];

    expect($finding->id)->toBe('page-setup-9')
        ->and($finding->recordLabel)->toBe('Record')
        ->and($finding->url)->toBe('/admin/pages/1')
        ->and($finding->remediation)->toBe('Fix it')
        ->and($finding->evidence)->toBe(['page' => 1]);
});

it('says when each slice was refreshed, including a slice that found nothing', function (): void {
    $store = resolve(ReportFindingStore::class);
    expect($store->refreshedAt(ReportFindingCategory::PublishingReadiness, 1))->toBeNull()
        ->and($store->oldestRefresh())->toBeNull();

    Date::setTestNow('2026-12-09 08:00:00');
    $store->replace(ReportFindingCategory::PublishingReadiness, 1, []);
    Date::setTestNow('2026-12-09 09:30:00');
    $store->replace(ReportFindingCategory::AccessibilityReadiness, 1, [reportFinding(ReportFindingSeverity::Warning, 'Alt text')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, 2, []);

    expect($store->refreshedAt(ReportFindingCategory::PublishingReadiness, 1)?->toDateTimeString())->toBe('2026-12-09 08:00:00')
        ->and($store->refreshedAt(ReportFindingCategory::AccessibilityReadiness, 1)?->toDateTimeString())->toBe('2026-12-09 09:30:00')
        ->and($store->oldestRefresh([1])?->toDateTimeString())->toBe('2026-12-09 08:00:00')
        ->and($store->oldestRefresh([2])?->toDateTimeString())->toBe('2026-12-09 09:30:00');

    Date::setTestNow('2026-12-09 10:00:00');
    $store->replace(ReportFindingCategory::PublishingReadiness, 1, []);

    expect($store->refreshedAt(ReportFindingCategory::PublishingReadiness, 1)?->toDateTimeString())->toBe('2026-12-09 10:00:00')
        ->and(DB::table(ReportFindingStore::slicesTable())->where('category', 'publishing_readiness')->where('site_id', 1)->count())->toBe(1);

    Date::setTestNow();
});

it('creates both tables with their indexes, drops them, and can run again', function (): void {
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_09_000001_create_capell_admin_report_findings_table.php';
    $findings = ReportFindingStore::table();
    $slices = ReportFindingStore::slicesTable();

    $migration->down();
    expect(Schema::hasTable($findings))->toBeFalse()
        ->and(Schema::hasTable($slices))->toBeFalse();

    $migration->up();
    $migration->up();

    expect(Schema::hasTable($findings))->toBeTrue()
        ->and(Schema::hasTable($slices))->toBeTrue()
        ->and(Schema::hasColumns($findings, ['site_id', 'category', 'finding_key', 'severity', 'title', 'description', 'evidence']))->toBeTrue()
        ->and(Schema::hasColumns($slices, ['site_id', 'category', 'refreshed_at']))->toBeTrue();

    $indexes = collect(Schema::getIndexes($findings))->map(fn (array $index): array => $index['columns'])->all();
    expect($indexes)->toContain(['category', 'site_id', 'severity'])
        ->and($indexes)->toContain(['site_id']);

    $migration->down();
    expect(Schema::hasTable($findings))->toBeFalse()
        ->and(Schema::hasTable($slices))->toBeFalse();
});

it('reads nothing and writes nothing while the table is not migrated', function (): void {
    DB::statement('DROP TABLE ' . ReportFindingStore::table());
    $store = resolve(ReportFindingStore::class);

    $store->replace(ReportFindingCategory::PublishingReadiness, 1, [reportFinding(ReportFindingSeverity::Critical, 'Ignored')]);

    expect($store->slice(ReportFindingCategory::PublishingReadiness, 1))->toBe([])
        ->and($store->needingAttention())->toBe([]);
});
