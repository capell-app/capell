<?php

declare(strict_types=1);

namespace Capell\Core\Support\SlowPages;

use Capell\Core\Enums\Diagnostics\SlowPageKind;

/** The switch and the limits in `capell.health.slow_pages`. */
final class SlowPageSettings
{
    /** Site health looks back this many days. */
    public const int WINDOW_DAYS = 7;

    /** Longer than the window, so the weekly message still knows what it reported before. */
    public const int RETENTION_DAYS = 28;

    private const array DEFAULT_LIMITS = [SlowPageKind::Visitor->value => 1000, SlowPageKind::Admin->value => 2000];

    public static function enabled(): bool
    {
        return filter_var(config('capell.health.slow_pages.enabled', true), FILTER_VALIDATE_BOOL);
    }

    /** Milliseconds after which a request counts as slow. */
    public static function limit(SlowPageKind $kind): int
    {
        $configured = config('capell.health.slow_pages.' . $kind->value . '_limit_ms');

        return is_numeric($configured) && $configured > 0 ? (int) $configured : self::DEFAULT_LIMITS[$kind->value];
    }

    /** Below this no request can be slow, whatever it asked for. */
    public static function lowestLimit(): int
    {
        return min(array_map(self::limit(...), SlowPageKind::cases()));
    }
}
