<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Impersonation;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Install\ApplicationInstallation;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;
use STS\FilamentImpersonate\ImpersonateManager;

/**
 * Switches the session only when ImpersonationRules allows it, so an action class or code of the application that
 * does not ask reaches the same answer. A model with Capell's trait is left as it was: the package asks it already.
 */
final class GuardedImpersonateManager extends ImpersonateManager
{
    #[Override]
    public function enter(Authenticatable $from, Authenticatable $to, ?string $guardName = null): bool
    {
        // In an embedded install, and before any install, the application's panel and accounts are its own.
        if (! InstallMode::isEmbedded()
            && resolve(ApplicationInstallation::class)->isInstalled()
            && (! ImpersonationRules::carriedBy($from) || ! ImpersonationRules::carriedBy($to))
            && ! resolve(ImpersonationRules::class)->allow($from, $to, $guardName)) {
            return false;
        }

        return parent::enter($from, $to, $guardName);
    }
}
