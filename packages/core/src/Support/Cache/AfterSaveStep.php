<?php

declare(strict_types=1);

namespace Capell\Core\Support\Cache;

/** The order in which the work of a save is done once it is committed. */
enum AfterSaveStep: int
{
    /** Say what changed, so that no copy made before now is used again. */
    case Mark = 0;

    /** Clear the keys the save named itself, so that the next step reads nothing old. */
    case Forget = 1;

    /** Work out which stored copies show what changed, and clear them. */
    case Clear = 2;

    /** What may only happen once nothing old can be read, such as purging the CDN. */
    case Finish = 3;
}
