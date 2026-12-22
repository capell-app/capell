<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Users;

use Capell\Admin\Support\Impersonation\ImpersonationRules;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Override;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Facades\Impersonation;

/**
 * The package's action, deciding by ImpersonationRules both when the button is shown and when it runs. The package
 * itself asks only the User model, and never says who is asking.
 */
class ImpersonateAction extends Impersonate
{
    /** @param mixed $target The package passes whatever the table row or page holds. */
    #[Override]
    protected function canImpersonate($target): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof Authenticatable
            && $target instanceof Authenticatable
            && ! ($actor instanceof Model && $target instanceof Model && $actor->is($target))
            && ! Impersonation::isImpersonating()
            && (! $this->isSoftDeleted($target) || config('filament-impersonate.allow_soft_deleted'))
            && resolve(ImpersonationRules::class)->allow($actor, $target, $this->getGuard());
    }
}
