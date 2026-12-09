<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Middleware;

use Capell\Admin\Enums\AdminHeaderItemEnum;
use Capell\Admin\Facades\CapellAdmin;
use Closure;
use Filament\Enums\GlobalSearchPosition;
use Filament\Facades\Filament;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\Panel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use WeakMap;

/**
 * Applies the site-wide header settings that live on the panel rather than in a view: the global
 * search box. Panel::globalSearch() sets the provider and the position together, and the panel object
 * outlives a request under Octane, so both are kept as the panel was configured and restored when
 * search is switched back on, instead of falling back to Filament's defaults.
 */
final class ApplyAdminHeaderSettings
{
    /**
     * Keyed by the panel object, so each panel keeps its own configuration and a rebuilt application starts afresh.
     *
     * @var WeakMap<Panel, array{provider: class-string<GlobalSearchProvider>|false, position: GlobalSearchPosition}>|null
     */
    private static ?WeakMap $configured = null;

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $panel = Filament::getCurrentPanel();

        if ($panel !== null) {
            self::$configured ??= new WeakMap;

            if (! isset(self::$configured[$panel])) {
                $provider = $panel->getGlobalSearchProvider();
                self::$configured[$panel] = [
                    'provider' => $provider instanceof GlobalSearchProvider ? $provider::class : false,
                    'position' => $panel->getGlobalSearchPosition(),
                ];
            }

            $configured = self::$configured[$panel];

            $panel->globalSearch(
                CapellAdmin::settings()->showsHeaderItem(AdminHeaderItemEnum::Search->value) ? $configured['provider'] : false,
                $configured['position'],
            );
        }

        return $next($request);
    }
}
