<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Controllers;

use Capell\Admin\Support\AdminRouteProvenance;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Asked by a page whose sign-in ended: is the person who opened it signed in again? Then it gets the token of the
 * new session, and its form can be saved. Somebody else's session gets nothing, so words are never saved in the
 * wrong name.
 */
final class SignedInAgainController
{
    private const string ROUTE = 'signed-in-again';

    public function __invoke(Request $request): JsonResponse
    {
        $person = Filament::auth()->user();
        $isSame = $person instanceof Authenticatable && self::isMarkOf($person, $request->string('person')->toString());

        return response()->json([
            'state' => $isSame ? 'again' : ($person instanceof Authenticatable ? 'other' : 'out'),
            'token' => $isSame ? csrf_token() : null,
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Whoever is signed out may ask too, so that a page can go on asking without an error in the log. */
    public static function registerRoute(Panel $panel): void
    {
        AdminRouteProvenance::panel(
            $panel->getId(),
            static fn (): mixed => Route::get('/signed-in-again', self::class)->name(self::ROUTE),
            guests: true,
        );
    }

    /** The address a page asks, with a mark of the person who is signed in while it is drawn. */
    public static function url(Panel $panel): ?string
    {
        $person = Filament::auth()->user();

        return $person instanceof Authenticatable
            ? $panel->route(self::ROUTE, ['person' => self::mark($person)])
            : null;
    }

    public static function isMarkOf(Authenticatable $person, string $mark): bool
    {
        return hash_equals(self::mark($person), $mark);
    }

    private static function mark(Authenticatable $person): string
    {
        return hash_hmac('sha256', 'signed-in-again|' . $person::class . '|' . $person->getAuthIdentifier(), (string) config('app.key'));
    }
}
