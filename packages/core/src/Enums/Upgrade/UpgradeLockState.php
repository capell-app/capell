<?php

declare(strict_types=1);

namespace Capell\Core\Enums\Upgrade;

enum UpgradeLockState: string
{
    /** The process that took the lock, or a program it started, still works. */
    case Running = 'running';

    /** That process is gone, but the database still works on the last statement it sent. */
    case DatabaseBusy = 'database_busy';

    /** That process is gone and nothing it started is left. */
    case Stopped = 'stopped';

    /** It was taken somewhere this server cannot look, so only the time limit ends it. */
    case Unknown = 'unknown';
}
