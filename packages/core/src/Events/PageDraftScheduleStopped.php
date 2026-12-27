<?php

declare(strict_types=1);

namespace Capell\Core\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** Somebody who may not publish the page changed a draft that was to go live by itself, so it does not any more. */
final readonly class PageDraftScheduleStopped
{
    /** @param  (Model&Authenticatable)|null  $scheduledBy  whoever chose the date, or null when their account is gone */
    public function __construct(public Model $record, public ?Model $scheduledBy, public Authenticatable $changedBy) {}
}
