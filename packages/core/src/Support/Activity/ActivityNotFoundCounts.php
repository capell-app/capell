<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Models\PageUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One not-found address per site, regardless of the spelling its historical rows kept. */
final class ActivityNotFoundCounts
{
    /**
     * Rows supply site_id, language, subject_key, total_count and last_seen_at. Keep identity in
     * SQL: PHP string keys cannot reproduce the database's collation (including accent folds).
     * LOWER also reconciles case-only edits on databases with case-sensitive default collations.
     *
     * @param  Builder  $rows  only not-found subjects, before any ranking or cap
     */
    public static function query(Builder $rows, bool $perLanguage = false): Builder
    {
        $partition = $perLanguage ? 'site_id, language, LOWER(subject_key)' : 'site_id, LOWER(subject_key)';
        $ranked = DB::query()->fromSub($rows, 'not_found')
            ->select(['site_id', 'language', 'subject_key'])
            ->selectRaw('SUM(total_count) OVER (PARTITION BY ' . $partition . ') AS total_count')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY ' . $partition . ' ORDER BY last_seen_at DESC, subject_key) AS spelling_rank');
        $current = PageUrl::query()->withTrashed()
            ->select('url')
            ->whereColumn('site_id', 'ranked.site_id')
            ->whereRaw('LOWER(url) = LOWER(ranked.subject_key)')
            ->orderBy('id')
            ->limit(1);

        // The most recent row supplies the fallback when no stored address still matches.
        return DB::query()->fromSub($ranked, 'ranked')
            ->where('spelling_rank', 1)
            ->select(['site_id', 'language', 'subject_key', 'total_count'])
            ->selectSub($current, 'current_path');
    }
}
