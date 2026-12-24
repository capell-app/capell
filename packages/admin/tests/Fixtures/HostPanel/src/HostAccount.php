<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A host application's User model as Laravel and Filament ship it: it says who may open the panel and has
 * none of Capell's or Spatie's traits, so any Capell screen that needs one fails here.
 */
final class HostAccount extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $table = 'users';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}
