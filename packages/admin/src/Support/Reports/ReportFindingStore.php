<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Reports;

use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Enums\Reports\ReportFindingCategory;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\TableName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * The shared store of what the admin reports find, one slice per category and site. A report replaces its
 * slice in one transaction when it is built; the Needs attention tile and each report read slices back.
 * Reads return nothing and writes are skipped while the table is not migrated yet.
 */
final class ReportFindingStore
{
    /** The most findings kept for one category and site; the most severe are kept first. */
    public const int SliceLimit = 500;

    public function __construct(private readonly RuntimeSchemaState $schema) {}

    public static function table(): string
    {
        return TableName::resolve('capell_admin_report_findings');
    }

    public static function slicesTable(): string
    {
        return TableName::resolve('capell_admin_report_finding_slices');
    }

    /**
     * Replace the whole slice for a category and site with these findings.
     *
     * @param  list<ReportFindingData>  $findings
     */
    public function replace(ReportFindingCategory $category, ?int $siteId, array $findings): void
    {
        if (! $this->usable()) {
            return;
        }

        usort($findings, fn (ReportFindingData $a, ReportFindingData $b): int => $this->rank($a->severity) <=> $this->rank($b->severity));
        $findings = array_slice($findings, 0, self::SliceLimit);

        $now = now();
        $rows = array_map(fn (ReportFindingData $finding, int $index): array => [
            'site_id' => $siteId,
            'category' => $category->value,
            'finding_key' => $finding->id ?? $category->value . '-' . $index,
            'severity' => $finding->severity->value,
            'title' => $finding->title,
            'description' => $finding->description,
            'record_label' => $finding->recordLabel,
            'action_label' => $finding->actionLabel,
            'url' => $finding->url,
            'remediation' => $finding->remediation,
            'evidence' => $finding->evidence === [] ? null : json_encode($finding->evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ], $findings, array_keys($findings));

        DB::transaction(function () use ($category, $siteId, $rows, $now): void {
            // Claiming the slice row first makes a second report replacing the same slice wait for this one.
            DB::table(self::slicesTable())->upsert(
                [['slice_key' => $this->sliceKey($category, $siteId), 'site_id' => $siteId, 'category' => $category->value, 'refreshed_at' => $now]],
                ['slice_key'],
                ['refreshed_at'],
            );

            DB::table(self::table())
                ->where('category', $category->value)
                ->when($siteId === null, fn ($query) => $query->whereNull('site_id'), fn ($query) => $query->where('site_id', $siteId))
                ->delete();

            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table(self::table())->insert($chunk);
            }
        });
    }

    /**
     * Replace the slice for every one of these sites in one go: a site with no findings in $bySite is cleared, so a
     * fixed problem leaves the store.
     *
     * @param  list<int>  $siteIds  Every site the report covered
     * @param  array<int, list<ReportFindingData>>  $bySite
     */
    public function replaceMany(ReportFindingCategory $category, array $siteIds, array $bySite): void
    {
        foreach ($siteIds as $siteId) {
            $this->replace($category, $siteId, $bySite[$siteId] ?? []);
        }
    }

    /**
     * When a slice was last replaced, or null if its report has never filled it. An empty slice still has a time.
     */
    public function refreshedAt(ReportFindingCategory $category, ?int $siteId = null): ?CarbonImmutable
    {
        if (! $this->usable()) {
            return null;
        }

        $raw = DB::table(self::slicesTable())
            ->where('slice_key', $this->sliceKey($category, $siteId))
            ->value('refreshed_at');

        return is_string($raw) ? CarbonImmutable::parse($raw) : null;
    }

    /**
     * The oldest refresh among the slices of these sites (null means every site), so a tile can say how stale
     * the least fresh data it shows is. Null when no slice has been filled.
     *
     * @param  list<int>|null  $siteIds
     */
    public function oldestRefresh(?array $siteIds = null): ?CarbonImmutable
    {
        if (! $this->usable()) {
            return null;
        }

        $raw = DB::table(self::slicesTable())
            ->when($siteIds !== null, fn ($query) => $query->where(fn ($inner) => $inner->whereIn('site_id', $siteIds)->orWhereNull('site_id')))
            ->min('refreshed_at');

        return is_string($raw) ? CarbonImmutable::parse($raw) : null;
    }

    /**
     * One category's slice for one site, most severe first. With no site it is the global findings only.
     *
     * @return list<ReportFindingData>
     */
    public function slice(ReportFindingCategory $category, ?int $siteId = null, ?int $limit = null): array
    {
        return $this->read(
            fn ($query) => $query->where('category', $category->value)
                ->when($siteId === null, fn ($q) => $q->whereNull('site_id'), fn ($q) => $q->where('site_id', $siteId)),
            $limit,
        );
    }

    /**
     * What needs attention across every slice: critical and warning findings, most severe first.
     *
     * @param  list<int>|null  $siteIds  Limit to these sites; null means every site.
     * @return list<ReportFindingData>
     */
    public function needingAttention(?array $siteIds = null, int $limit = 3): array
    {
        return $this->read(
            fn ($query) => $query
                ->whereIn('severity', [ReportFindingSeverity::Critical->value, ReportFindingSeverity::Warning->value])
                ->when($siteIds !== null, fn ($q) => $q->where(fn ($inner) => $inner->whereIn('site_id', $siteIds)->orWhereNull('site_id'))),
            $limit,
        );
    }

    /**
     * @param  callable(Builder): mixed  $scope
     * @return list<ReportFindingData>
     */
    private function read(callable $scope, ?int $limit): array
    {
        if (! $this->usable()) {
            return [];
        }

        $query = DB::table(self::table());
        $scope($query);

        $findings = $query
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->orderBy('id')
            ->when($limit !== null, fn ($q) => $q->limit($limit))
            ->get()
            ->map(fn (object $row): ReportFindingData => new ReportFindingData(
                severity: ReportFindingSeverity::from((string) $row->severity),
                title: (string) $row->title,
                description: (string) $row->description,
                recordLabel: $row->record_label,
                actionLabel: $row->action_label,
                url: $row->url,
                id: (string) $row->finding_key,
                remediation: $row->remediation,
                evidence: $this->evidence($row->evidence),
            ))
            ->all();

        return array_values($findings);
    }

    /** @return array<string, mixed> */
    private function evidence(mixed $raw): array
    {
        if (! is_string($raw)) {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function sliceKey(ReportFindingCategory $category, ?int $siteId): string
    {
        return $category->value . ':' . ($siteId ?? 'global');
    }

    private function rank(ReportFindingSeverity $severity): int
    {
        return match ($severity) {
            ReportFindingSeverity::Critical => 0,
            ReportFindingSeverity::Warning => 1,
            ReportFindingSeverity::Info => 2,
        };
    }

    private function usable(): bool
    {
        try {
            return $this->schema->hasTable(self::table()) && $this->schema->hasTable(self::slicesTable());
        } catch (Throwable) {
            return false;
        }
    }
}
