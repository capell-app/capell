<?php

declare(strict_types=1);

namespace Capell\Core\Actions\SlowPages;

use Capell\Core\Models\SlowPageDay;
use Illuminate\Database\Eloquent\Builder;

/** Forgets what was counted for one page, so it comes back only when it is slow again. */
final class MendSlowPageAction
{
    /**
     * @param  int|null  $siteId  The site the person is looking at; a page of another site is left alone.
     * @param  bool  $ofNoSite  Whether the person may also settle what every site shares, such as a screen of the admin.
     */
    public function handle(string $key, ?int $siteId, bool $ofNoSite = false): bool
    {
        if ($siteId === null && ! $ofNoSite) {
            return false;
        }

        return SlowPageDay::query()
            ->where('subject_key', $key)
            ->where(static fn (Builder $query): Builder => $query
                ->when($siteId !== null, static fn (Builder $query): Builder => $query->where('site_id', $siteId))
                ->when($ofNoSite, static fn (Builder $query): Builder => $query->orWhereNull('site_id')))
            ->delete() > 0;
    }
}
