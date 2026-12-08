<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Embedded;

use Capell\Admin\Support\SitePermissionScopeResolver;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * On a host's own screens Capell's site scope middleware does not run, so a check that reads
 * a person's Capell templates would see only those given on every site. This runs the check in
 * the site the person would be working in on a Capell screen, so someone given a template on one
 * site still sees Capell's navigation and widgets there. Where a scope is already set, as on
 * Capell's screens, or outside an embedded install, the check runs as it is.
 */
final class EmbeddedSiteScope
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $check
     * @return TResult
     */
    public static function run(Closure $check): mixed
    {
        if (! InstallMode::isEmbedded() || PermissionTeamContext::activeTeamId() !== null) {
            return $check();
        }

        $request = request();
        $siteId = resolve(SitePermissionScopeResolver::class)->permissionTeamId($request);

        if ($siteId === null) {
            return $check();
        }

        $user = $request->user();

        return PermissionTeamContext::run($siteId, $check, $user instanceof Model ? $user : null);
    }
}
