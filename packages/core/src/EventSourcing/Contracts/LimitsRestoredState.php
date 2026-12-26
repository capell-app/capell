<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Contracts;

use Capell\Core\EventSourcing\Rollback\RestorableSectionData;
use Capell\Core\Models\Page;

/**
 * For a {@see PageStateContributor} whose section cannot always be put back in full, because other pages use part of it
 * or the person restoring may not change it. The preview then shows what a restore really does, and says what stays.
 */
interface LimitsRestoredState
{
    /**
     * The section as it would be after restoring this state now. What cannot be put back is as it is now, with a note
     * that says so. Reads only.
     *
     * @param  array<array-key, mixed>  $state
     */
    public function restorable(Page $page, array $state): RestorableSectionData;
}
