<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Middleware;

use Capell\Admin\Enums\AdminHeaderItemEnum;
use Capell\Admin\Facades\CapellAdmin;
use Closure;
use Filament\Facades\Filament;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the site-wide header settings that live on the panel rather than in a view: the global
 * search box. The panel object outlives a request under Octane, so the configured provider is kept
 * and restored when search is switched back on, instead of being replaced by Filament's default.
 */
final class ApplyAdminHeaderSettings
{
    /** @var array<string, class-string<GlobalSearchProvider>|false> */
    private static array $configuredProviders = [];

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $panel = Filament::getCurrentPanel();

        if ($panel !== null) {
            $panelId = $panel->getId();

            if (! array_key_exists($panelId, self::$configuredProviders)) {
                $provider = $panel->getGlobalSearchProvider();
                self::$configuredProviders[$panelId] = $provider instanceof GlobalSearchProvider ? $provider::class : false;
            }

            $panel->globalSearch(
                CapellAdmin::settings()->showsHeaderItem(AdminHeaderItemEnum::Search->value)
                    ? self::$configuredProviders[$panelId]
                    : false,
            );
        }

        return $next($request);
    }
}
