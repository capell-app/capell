<?php

declare(strict_types=1);

namespace Capell\Marketplace\Enums;

/** Who makes the copy of the database before an update. */
enum UpdateEverythingCopy: string
{
    /** SQLite is one file, so the update copies it. */
    case Automatic = 'automatic';
    /** The site has Capell's backups set up. */
    case Backup = 'backup';
    /** Nothing here can make one, so the person says that they have one. */
    case Person = 'person';
}
