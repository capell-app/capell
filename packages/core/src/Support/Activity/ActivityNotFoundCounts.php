<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Models\PageUrl;
use Illuminate\Database\Query\Builder;

/** Not-found address equality belongs to the stored key's column collation. */
final class ActivityNotFoundCounts
{
    /**
     * @param  Builder  $rows  site_id, language, subject_key and total_count, before any cap
     */
    public static function query(Builder $rows, bool $perLanguage = false): Builder
    {
        $current = PageUrl::query()->withTrashed()
            ->select('url')
            ->whereColumn('site_id', 'not_found.site_id')
            ->whereColumn('url', 'not_found.subject_key')
            ->orderBy('id')
            ->limit(1);
        $addresses = $rows->newQuery()->fromSub($rows, 'not_found')
            ->select(['site_id', 'language', 'subject_key', 'total_count'])
            ->selectSub($current, 'current_path');

        // Keep the original column in GROUP BY: LOWER and PHP keys change its equality rule.
        // A current stored spelling wins; MIN supplies a SQL-selected fallback after removal.
        $counts = $rows->newQuery()->fromSub($addresses, 'addresses')
            ->selectRaw('COALESCE(MIN(current_path), MIN(subject_key)) AS subject_key')
            ->selectRaw('SUM(total_count) AS total_count')
            ->groupBy('addresses.subject_key');

        if ($perLanguage) {
            $counts->addSelect(['site_id', 'language'])->groupBy('site_id', 'language');
        }

        return $counts;
    }
}
