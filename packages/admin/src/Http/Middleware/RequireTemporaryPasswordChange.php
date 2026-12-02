<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Middleware;

use Capell\Admin\Filament\Pages\Auth\ChangeTemporaryPassword;
use Capell\Core\Support\Auth\TemporaryAdminPassword;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Keeps someone who signed in with a temporary password on the change-password page until they have
 * chosen their own. Signing out stays available.
 */
final readonly class RequireTemporaryPasswordChange
{
    public function __construct(private TemporaryAdminPassword $temporaryAdminPassword) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $user = Filament::auth()->user();
        $panel = Filament::getCurrentPanel();

        if (! $user instanceof Model || $panel === null || ! $this->temporaryAdminPassword->requiresCoreChange($user)) {
            return $next($request);
        }

        $routeName = (string) $request->route()?->getName();

        if ($routeName === $panel->generateRouteName(ChangeTemporaryPassword::ROUTE_NAME) || Str::endsWith($routeName, '.auth.logout')) {
            return $next($request);
        }

        return redirect()->to(ChangeTemporaryPassword::url($panel));
    }
}
