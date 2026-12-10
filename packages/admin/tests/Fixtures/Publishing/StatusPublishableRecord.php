<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Publishing;

use Capell\Core\Models\Concerns\HasPublishDates;
use Capell\Core\Models\Concerns\HasStatus;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Contracts\Statusable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Override;

/**
 * Minimal record that is both Publishable and Statusable, as a Widget is, for the publish
 * panel's combined rendering path.
 *
 * @property bool $status
 */
final class StatusPublishableRecord extends Model implements Publishable, Statusable
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    use HasPublishDates;

    /** @use HasStatus<self> */
    use HasStatus;

    use SoftDeletes;

    protected $table = 'status_publishable_records';

    protected $guarded = [];

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return ['visible_from' => 'immutable_datetime', 'visible_until' => 'immutable_datetime'];
    }
}
