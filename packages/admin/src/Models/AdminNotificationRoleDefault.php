<?php

declare(strict_types=1);

namespace Capell\Admin\Models;

use Capell\Core\Concerns\HasCapellTable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * What people with a role get from a notification group until they choose for themselves.
 *
 * @property int $id
 * @property string $role_key
 * @property string $group_key
 * @property list<string> $channels
 * @property bool $people_may_change
 */
final class AdminNotificationRoleDefault extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $table = 'capell_admin_notification_role_defaults';

    protected $fillable = [
        'role_key',
        'group_key',
        'channels',
        'people_may_change',
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'channels' => 'array',
            'people_may_change' => 'boolean',
        ];
    }
}
