<?php

declare(strict_types=1);

namespace Capell\Admin\Models\Concerns;

use Capell\Admin\Support\Impersonation\ImpersonationRules;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;

/** Capell's rule about impersonation as methods of the User model, where the application can change them. */
trait HasImpersonation
{
    public function canImpersonate(): bool
    {
        return resolve(ImpersonationRules::class)->mayImpersonate($this);
    }

    /** Without an actor, the person who is signed in is asking. */
    public function canBeImpersonated(?Authenticatable $actor = null): bool
    {
        return resolve(ImpersonationRules::class)->mayBeImpersonated($this, $actor ?? Filament::auth()->user() ?? auth()->user());
    }
}
