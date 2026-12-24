<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Embedded;

use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Livewire\Livewire;

/**
 * Tells Capell's own screens apart from the host's in a panel Capell is embedded in, so
 * Capell's middleware, header and table defaults apply only where Capell owns the screen.
 */
final class CapellScreen
{
    private const string NAMESPACE = 'Capell\\';

    public static function isCapellClass(?string $class): bool
    {
        return $class !== null && str_starts_with(ltrim($class, '\\'), self::NAMESPACE);
    }

    public static function isCapellObject(?object $object): bool
    {
        return $object !== null && self::isCapellClass($object::class);
    }

    public static function isCapellRoute(?Route $route): bool
    {
        if (! $route instanceof Route) {
            return false;
        }

        $action = $route->getAction('uses');

        return is_string($action) && self::isCapellClass($route->getControllerClass());
    }

    public static function isCapellRequest(Request $request): bool
    {
        return self::isCapellRoute($request->route());
    }

    /** Whether this person may use any of Capell's screens in a host's panel, on whichever site. */
    public static function isFor(mixed $person): bool
    {
        return $person instanceof Authenticatable && resolve(EmbeddedUserAccess::class)->usesCapell($person);
    }

    /**
     * The screen being rendered now: the matched route on a full page load, or the Livewire
     * component being updated, so a Capell page keeps its header extensions after an update.
     */
    public static function isCurrent(): bool
    {
        $route = request()->route();

        if ($route instanceof Route && self::isCapellRoute($route)) {
            return true;
        }

        $component = Livewire::current();

        return is_object($component) && self::isCapellObject($component);
    }
}
