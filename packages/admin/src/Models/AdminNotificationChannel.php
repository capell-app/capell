<?php

declare(strict_types=1);

namespace Capell\Admin\Models;

use Capell\Core\Concerns\HasCapellTable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * What Capell keeps about a notification channel: how it is connected, and when a message last failed.
 *
 * @property int $id
 * @property string $channel
 * @property string|null $connection a secret; encrypted, and never put on a screen again
 * @property string|null $connection_label the name people know the connection by, such as "#website"
 * @property CarbonImmutable|null $last_failed_at empty again after a message got through
 */
final class AdminNotificationChannel extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $table = 'capell_admin_notification_channels';

    protected $fillable = [
        'channel',
        'connection',
        'connection_label',
        'last_failed_at',
    ];

    protected $hidden = ['connection'];

    #[Override]
    protected function casts(): array
    {
        return [
            'connection' => 'encrypted',
            'last_failed_at' => 'immutable_datetime',
        ];
    }
}
