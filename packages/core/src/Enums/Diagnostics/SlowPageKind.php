<?php

declare(strict_types=1);

namespace Capell\Core\Enums\Diagnostics;

/** Who waits for the page: visitors of the site, or the people who work in the admin. Each has a limit of its own. */
enum SlowPageKind: string
{
    case Visitor = 'visitor';
    case Admin = 'admin';
}
