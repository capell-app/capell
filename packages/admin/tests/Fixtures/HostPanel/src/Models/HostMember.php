<?php

declare(strict_types=1);

namespace Acme\HostPanel\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Override;
use Spatie\Permission\Traits\HasRoles;

/** A host application's User model with roles of the application's own, kept in Spatie's tables. */
final class HostMember extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    use HasRoles;
    use Notifiable;

    protected $table = 'users';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    #[Override]
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}
