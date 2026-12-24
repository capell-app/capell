<?php

declare(strict_types=1);

namespace Capell\Core\Enums;

enum PackageCacheState: string
{
    /** The cache was built from the Composer packages installed now. */
    case Current = 'current';

    /** No cache has been built. Production web requests refuse to boot without one. */
    case Missing = 'missing';

    /** The installed Composer packages changed after the cache was built. */
    case Stale = 'stale';

    /** The automatic rebuild after Composer's package:discover failed, so the cache may describe the old set. */
    case RebuildFailed = 'rebuild_failed';

    /** Files of a package that composer.lock asks for are missing or cannot be read. */
    case Incomplete = 'incomplete';

    public function isOutOfDate(): bool
    {
        return in_array($this, [self::Stale, self::RebuildFailed, self::Incomplete], true);
    }
}
