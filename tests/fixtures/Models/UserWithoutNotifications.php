<?php

declare(strict_types=1);

namespace Capell\Tests\Fixtures\Models;

use BezhanSalleh\FilamentShield\Traits\HasPanelShield;
use Capell\Core\Models\Concerns\HasSitePermissions;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Override;
use Spatie\Permission\Traits\HasRoles;

/** The people of an application whose user model does not use Laravel's Notifiable. They hold {@see User}'s roles. */
class UserWithoutNotifications extends Authenticatable implements FilamentUser
{
    use HasFactory;
    use HasPanelShield;
    use HasRoles;
    use HasSitePermissions;

    protected $table = 'users';

    protected string $guard_name = 'web';

    #[Override]
    public function getMorphClass(): string
    {
        return new User()->getMorphClass();
    }
}
