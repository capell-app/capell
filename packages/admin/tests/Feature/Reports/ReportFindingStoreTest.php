<?php

declare(strict_types=1);

use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Enums\Reports\ReportFindingCategory;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Admin\Support\Reports\ReportFindingStore;
use Illuminate\Support\Facades\DB;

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

it('reads nothing and writes nothing while the table is not migrated', function (): void {
    DB::statement('DROP TABLE ' . ReportFindingStore::table());
    $store = resolve(ReportFindingStore::class);

    $store->replace(ReportFindingCategory::PublishingReadiness, 1, [reportFinding(ReportFindingSeverity::Critical, 'Ignored')]);

    expect($store->slice(ReportFindingCategory::PublishingReadiness, 1))->toBe([])
        ->and($store->needingAttention())->toBe([]);
});
