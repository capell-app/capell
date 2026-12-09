<?php

declare(strict_types=1);

use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Enums\Reports\ReportFindingCategory;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Admin\Support\Reports\ReportFindingStore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Database\RuntimeSchemaState;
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

/**
 * Run DDL on a throwaway in-memory SQLite connection. On MySQL every DDL statement commits the
 * test transaction, so doing it on the default connection would leave rows committed and the
 * findings tables dropped for the rest of the worker's run.
 */
function withReportFindingsConnection(Closure $callback): void
{
    $original = DB::getDefaultConnection();
    config()->set('database.connections.report-findings-ddl', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::setDefaultConnection('report-findings-ddl');

    try {
        $callback();
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('report-findings-ddl');
    }
}

/**
 * @param  list<ReportFindingData>  $findings
 * @return list<string>
 */
function reportTitles(array $findings): array
{
    return array_map(fn (ReportFindingData $f): string => $f->title, $findings);
}

it('replaces only the slice a report owns', function (): void {
    $site = Site::factory()->createOne()->id;
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PublishingReadiness, $site, [reportFinding(ReportFindingSeverity::Critical, 'Old publishing', 'p-1')]);
    $store->replace(ReportFindingCategory::AccessibilityReadiness, $site, [reportFinding(ReportFindingSeverity::Warning, 'Alt text', 'a-1')]);

    $store->replace(ReportFindingCategory::PublishingReadiness, $site, [reportFinding(ReportFindingSeverity::Critical, 'New publishing', 'p-2')]);

    expect(reportTitles($store->slice(ReportFindingCategory::PublishingReadiness, $site)))->toBe(['New publishing'])
        ->and(reportTitles($store->slice(ReportFindingCategory::AccessibilityReadiness, $site)))->toBe(['Alt text'])
        ->and(DB::table(ReportFindingStore::slicesTable())->count())->toBe(2);
});

it('keeps another site’s slice when one site is replaced', function (): void {
    [$one, $two] = [Site::factory()->createOne()->id, Site::factory()->createOne()->id];
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PublishingReadiness, $one, [reportFinding(ReportFindingSeverity::Critical, 'Site one')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, $two, [reportFinding(ReportFindingSeverity::Critical, 'Site two')]);

    $store->replace(ReportFindingCategory::PublishingReadiness, $one, []);

    expect($store->slice(ReportFindingCategory::PublishingReadiness, $one))->toBe([])
        ->and($store->slice(ReportFindingCategory::PublishingReadiness, $two))->toHaveCount(1);
});

it('returns only global findings for a null site, never another site’s', function (): void {
    $site = Site::factory()->createOne()->id;
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PageSetup, $site, [reportFinding(ReportFindingSeverity::Critical, 'Site finding')]);
    $store->replace(ReportFindingCategory::PageSetup, null, [reportFinding(ReportFindingSeverity::Warning, 'Global finding')]);

    expect(reportTitles($store->slice(ReportFindingCategory::PageSetup)))->toBe(['Global finding'])
        ->and(reportTitles($store->slice(ReportFindingCategory::PageSetup, $site)))->toBe(['Site finding']);

    $store->replace(ReportFindingCategory::PageSetup, null, []);
    expect($store->slice(ReportFindingCategory::PageSetup))->toBe([])
        ->and(DB::table(ReportFindingStore::slicesTable())->where('slice_key', 'page_setup:global')->count())->toBe(1);
});

it('feeds the attention list from every slice, most severe first, without info findings', function (): void {
    $site = Site::factory()->createOne()->id;
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::AccessibilityReadiness, $site, [
        reportFinding(ReportFindingSeverity::Info, 'Just so you know'),
        reportFinding(ReportFindingSeverity::Warning, 'Missing alt text'),
    ]);
    $store->replace(ReportFindingCategory::PublishingReadiness, $site, [reportFinding(ReportFindingSeverity::Critical, 'Page cannot publish')]);

    expect(reportTitles($store->needingAttention(null, 10)))->toBe(['Page cannot publish', 'Missing alt text']);
});

it('limits the attention list to the sites a person may see', function (): void {
    [$visible, $hidden] = [Site::factory()->createOne()->id, Site::factory()->createOne()->id];
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PublishingReadiness, $visible, [reportFinding(ReportFindingSeverity::Critical, 'Visible')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, $hidden, [reportFinding(ReportFindingSeverity::Critical, 'Hidden')]);

    expect(reportTitles($store->needingAttention([$visible], 10)))->toBe(['Visible']);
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
    [$one, $two] = [Site::factory()->createOne()->id, Site::factory()->createOne()->id];
    $store = resolve(ReportFindingStore::class);
    expect($store->refreshedAt(ReportFindingCategory::PublishingReadiness, $one))->toBeNull()
        ->and($store->oldestRefresh())->toBeNull();

    Date::setTestNow('2026-12-09 08:00:00');
    $store->replace(ReportFindingCategory::PublishingReadiness, $one, []);
    Date::setTestNow('2026-12-09 09:30:00');
    $store->replace(ReportFindingCategory::AccessibilityReadiness, $one, [reportFinding(ReportFindingSeverity::Warning, 'Alt text')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, $two, []);

    expect($store->refreshedAt(ReportFindingCategory::PublishingReadiness, $one)?->toDateTimeString())->toBe('2026-12-09 08:00:00')
        ->and($store->refreshedAt(ReportFindingCategory::AccessibilityReadiness, $one)?->toDateTimeString())->toBe('2026-12-09 09:30:00')
        ->and($store->oldestRefresh([$one])?->toDateTimeString())->toBe('2026-12-09 08:00:00')
        ->and($store->oldestRefresh([$two])?->toDateTimeString())->toBe('2026-12-09 09:30:00');

    Date::setTestNow('2026-12-09 10:00:00');
    $store->replace(ReportFindingCategory::PublishingReadiness, $one, []);

    expect($store->refreshedAt(ReportFindingCategory::PublishingReadiness, $one)?->toDateTimeString())->toBe('2026-12-09 10:00:00')
        ->and(DB::table(ReportFindingStore::slicesTable())->where('slice_key', 'publishing_readiness:' . $one)->count())->toBe(1);

    Date::setTestNow();
});

it('removes a site’s findings and slices when the site is deleted', function (): void {
    [$gone, $kept] = [Site::factory()->createOne(), Site::factory()->createOne()];
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::PublishingReadiness, $gone->id, [reportFinding(ReportFindingSeverity::Critical, 'Doomed')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, $kept->id, [reportFinding(ReportFindingSeverity::Critical, 'Survivor')]);
    $store->replace(ReportFindingCategory::PageSetup, null, [reportFinding(ReportFindingSeverity::Warning, 'Global')]);

    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA foreign_keys = ON');
    }

    $gone->forceDelete();

    expect(DB::table(ReportFindingStore::table())->where('site_id', $gone->id)->count())->toBe(0)
        ->and(DB::table(ReportFindingStore::slicesTable())->where('site_id', $gone->id)->count())->toBe(0)
        ->and(reportTitles($store->slice(ReportFindingCategory::PublishingReadiness, $kept->id)))->toBe(['Survivor'])
        ->and(reportTitles($store->slice(ReportFindingCategory::PageSetup)))->toBe(['Global']);
});

it('creates both tables with their keys and indexes, drops them, and can run again', function (): void {
    withReportFindingsConnection(function (): void {
        $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_09_000001_create_capell_admin_report_findings_table.php';
        $findings = ReportFindingStore::table();
        $slices = ReportFindingStore::slicesTable();

        $migration->down();
        expect(Schema::hasTable($findings))->toBeFalse()
            ->and(Schema::hasTable($slices))->toBeFalse();

        $migration->up();
        $migration->up();

        expect(Schema::hasColumns($findings, ['site_id', 'category', 'finding_key', 'severity', 'title', 'description', 'evidence']))->toBeTrue()
            ->and(Schema::hasColumns($slices, ['site_id', 'category', 'slice_key', 'refreshed_at']))->toBeTrue();

        $indexes = collect(Schema::getIndexes($findings))->map(fn (array $index): array => $index['columns'])->all();
        $sliceIndexes = collect(Schema::getIndexes($slices))->filter(fn (array $index): bool => $index['unique'])->map(fn (array $index): array => $index['columns'])->all();
        $foreign = collect(Schema::getForeignKeys($findings))->map(fn (array $key): array => [$key['columns'], $key['on_delete']])->all();

        expect($indexes)->toContain(['category', 'site_id', 'severity'])
            ->and($sliceIndexes)->toContain(['slice_key'])
            ->and($foreign)->toContain([['site_id'], 'cascade']);

        $migration->down();
        expect(Schema::hasTable($findings))->toBeFalse()
            ->and(Schema::hasTable($slices))->toBeFalse();
    });
});

it('reads nothing and writes nothing while either table is not migrated', function (string $missing): void {
    withReportFindingsConnection(function () use ($missing): void {
        (require dirname(__DIR__, 3) . '/database/migrations/2026_12_09_000001_create_capell_admin_report_findings_table.php')->up();
        $store = new ReportFindingStore(new RuntimeSchemaState);
        $site = 1;
        Schema::drop($missing === 'findings' ? ReportFindingStore::table() : ReportFindingStore::slicesTable());

        $store->replace(ReportFindingCategory::PublishingReadiness, $site, [reportFinding(ReportFindingSeverity::Critical, 'Ignored')]);

        expect($store->slice(ReportFindingCategory::PublishingReadiness, $site))->toBe([])
            ->and($store->needingAttention())->toBe([])
            ->and($store->refreshedAt(ReportFindingCategory::PublishingReadiness, $site))->toBeNull()
            ->and($store->oldestRefresh())->toBeNull();
    });
})->with(['findings', 'slices']);
