<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\Models\Layout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Whether someone may change how a page is laid out: the editLayout ability on
 * the page and on its layout, the same pair the layout editor checks.
 */
final class PageLayoutEditAccess
{
    public static function allows(?Authenticatable $actor, ?Model $page, ?Layout $layout): bool
    {
        if (! $actor instanceof Authenticatable || ! $page instanceof Model || ! $layout instanceof Layout) {
            return false;
        }

        return self::allowsOn($actor, $page) && self::allowsOn($actor, $layout);
    }

    private static function allowsOn(Authenticatable $actor, Model $record): bool
    {
        $policy = Gate::getPolicyFor($record);

        // A record without a policy is governed by the page edit rights already checked.
        if ($policy === null) {
            return true;
        }

        return Gate::forUser($actor)->allows(method_exists($policy, 'editLayout') ? 'editLayout' : 'update', $record);
    }
}
