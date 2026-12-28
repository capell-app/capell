<?php

declare(strict_types=1);

namespace Capell\Core\Enums;

/** What became of an extension's data when somebody asked for it to be deleted. */
enum ExtensionDataDeletionEnum: string
{
    /** The extension's own step has begun. Until another answer follows, some of the data can be gone. */
    case Started = 'started';

    case Deleted = 'deleted';

    /** An earlier uninstall deleted it, and the extension has not been installed since. */
    case DeletedEarlier = 'deleted_earlier';

    /** The extension brings no step for it, so all of its data is still there. */
    case NoStep = 'no_step';

    public function isGone(): bool
    {
        return $this === self::Deleted || $this === self::DeletedEarlier;
    }
}
