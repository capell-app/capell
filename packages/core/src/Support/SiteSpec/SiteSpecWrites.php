<?php

declare(strict_types=1);

namespace Capell\Core\Support\SiteSpec;

use Capell\Core\Models\Site;
use Capell\Core\Support\Json\JsonCodec;
use Closure;

/**
 * What a SiteSpec last left in each place it wrote, kept on the site as short hashes. An apply writes only where the
 * site still holds that, or holds nothing: what somebody changed since, or made themselves, stays.
 *
 * A package's applier asks {@see self::mayWrite()} before it writes and calls {@see self::remember()} with what is
 * stored afterwards. Both work on the site as it is in memory; Core saves it once every part has run.
 *
 * @api
 */
final class SiteSpecWrites
{
    public const string META_KEY = 'site_spec_written';

    private static bool $overChanges = false;

    /**
     * Runs an apply that also writes over what somebody changed, for a person who asked for that.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $apply
     * @return TResult
     */
    public static function overChanges(Closure $apply): mixed
    {
        $before = self::$overChanges;
        self::$overChanges = true;

        try {
            return $apply();
        } finally {
            self::$overChanges = $before;
        }
    }

    /**
     * @param  string  $place  A name for one thing a spec writes, such as `navigation:main`.
     * @param  mixed  $current  What is stored there now; null when there is nothing.
     */
    public static function mayWrite(Site $site, string $place, mixed $current): bool
    {
        if (self::$overChanges) {
            return true;
        }

        $left = self::all($site)[$place] ?? null;

        if ($left === null) {
            return in_array($current, [null, '', []], true);
        }

        return $left === self::hash($current);
    }

    /** Whether this apply also writes over what somebody changed. */
    public static function writesOverChanges(): bool
    {
        return self::$overChanges;
    }

    /** Whether an apply has written to this place on this site. */
    public static function knows(Site $site, string $place): bool
    {
        return isset(self::all($site)[$place]);
    }

    public static function remember(Site $site, string $place, mixed $stored): void
    {
        $site->meta = [...($site->meta ?? []), self::META_KEY => [...self::all($site), $place => self::hash($stored)]];
    }

    /** @return array<array-key, mixed> */
    private static function all(Site $site): array
    {
        $written = ($site->meta ?? [])[self::META_KEY] ?? null;

        return is_array($written) ? $written : [];
    }

    private static function hash(mixed $value): string
    {
        return substr(hash('sha256', JsonCodec::encode(SiteSpecJson::sortKeys(['value' => $value]))), 0, 16);
    }
}
