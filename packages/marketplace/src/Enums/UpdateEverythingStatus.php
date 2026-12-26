<?php

declare(strict_types=1);

namespace Capell\Marketplace\Enums;

enum UpdateEverythingStatus: string
{
    /** A worker is asking Composer what would change. */
    case Looking = 'looking';
    /** The list is there and waits for the person's yes. */
    case Ready = 'ready';
    /** The look itself said no. Nothing was changed. */
    case Refused = 'refused';
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    /** It failed before the database changed, and everything is as it was. */
    case WentBack = 'went_back';
    /** It failed and the site is closed until a person acts. */
    case Closed = 'closed';

    public function isActive(): bool
    {
        return in_array($this, [self::Looking, self::Queued, self::Running], true);
    }
}
