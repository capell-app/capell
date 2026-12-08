<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Per-person choices for a list, such as a remembered layout. The admin's per-user
 * preference store implements this; until one is bound, the kit falls back to each
 * caller's default and remembers nothing.
 */
interface ListKitPreferences
{
    public function get(?Authenticatable $user, string $key, mixed $default = null): mixed;

    public function put(?Authenticatable $user, string $key, mixed $value): void;
}
