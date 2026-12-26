<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Publishing;

use Capell\Core\Models\PageDraft;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Bound by the extension that lets a site ask for approval before a change goes live. Without it, or while it answers
 * no, nobody is offered anything to do with approval: somebody who may not publish saves a draft.
 */
interface PageApprovals
{
    /** Whether changes to this page, or record like one, need approval on its site. */
    public function areOnFor(Model $record): bool;

    /**
     * Somebody pressed Send for review. Their changes are in the page already when visitors do not see it, or in its
     * {@see PageDraft} when they do.
     */
    public function sendForReview(Model $record, Authenticatable $sender): void;
}
