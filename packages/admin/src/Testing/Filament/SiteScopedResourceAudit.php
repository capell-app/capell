<?php

declare(strict_types=1);

namespace Capell\Admin\Testing\Filament;

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Finds Filament resources that would show one site's records to people who may only use
 * another site.
 *
 * A resource is site-owned when its model's table has a `site_id` column, read from the
 * test database rather than declared, so a new package resource is checked without anyone
 * listing it. Such a resource must narrow both its list query and its global search query
 * for a person restricted to some sites: extending SiteScopedResource does that, and so
 * does calling SiteAccess::scope() itself. A resource that is meant to be the same on every
 * site is listed in the allowlist with its reason.
 *
 * Packages call it from their own tests with the resources their panels register.
 */
final class SiteScopedResourceAudit
{
    /**
     * Every resource registered on any panel.
     *
     * @return list<class-string<resource>>
     */
    public static function registeredResources(): array
    {
        $resources = [];

        foreach (Filament::getPanels() as $panel) {
            if (! $panel instanceof Panel) {
                continue;
            }

            foreach ($panel->getResources() as $resource) {
                if (is_subclass_of($resource, Resource::class)) {
                    $resources[] = $resource;
                }
            }
        }

        return array_values(array_unique($resources));
    }

    /**
     * The site-owned resources whose list or global search query is not narrowed for a person
     * restricted to some sites, each with what is wrong.
     *
     * @param  iterable<class-string<resource>>  $resources
     * @param  Authenticatable  $restricted  someone who may use some sites but not all of them
     * @param  Authenticatable  $global  someone who may use every site
     * @param  array<class-string, string>  $allowlist  resources that are the same on every site, with the reason
     * @return array<class-string, string>
     */
    public static function unscoped(iterable $resources, Authenticatable $restricted, Authenticatable $global, array $allowlist = []): array
    {
        $failures = [];

        foreach ($resources as $resource) {
            if (array_key_exists($resource, $allowlist)) {
                continue;
            }

            if (! self::isSiteOwned($resource)) {
                continue;
            }

            foreach (['getEloquentQuery' => 'list', 'getGlobalSearchEloquentQuery' => 'global search'] as $method => $label) {
                $narrowed = self::sql($resource, $method, $restricted);
                $open = self::sql($resource, $method, $global);

                if ($narrowed === $open) {
                    $failures[$resource] = sprintf("%s query is not narrowed to the person's sites; extend SiteScopedResource or call SiteAccess::scope()", $label);

                    break;
                }
            }
        }

        return $failures;
    }

    /**
     * Whether the resource's model table has a `site_id` column.
     *
     * @param  class-string<resource>  $resource
     */
    public static function isSiteOwned(string $resource): bool
    {
        $model = $resource::getModel();

        if (! is_subclass_of($model, Model::class)) {
            return false;
        }

        try {
            $instance = new $model;

            return Schema::connection($instance->getConnectionName())->hasColumn($instance->getTable(), 'site_id');
        } catch (Throwable) {
            return false;
        }
    }

    /** @param  class-string<resource>  $resource */
    private static function sql(string $resource, string $method, Authenticatable $actor): string
    {
        $guard = Auth::guard();
        $previous = $guard->user();
        $guard->setUser($actor);

        try {
            /** @var Builder<Model> $query */
            $query = $resource::$method();

            return $query->toRawSql();
        } finally {
            if ($previous instanceof Authenticatable) {
                $guard->setUser($previous);
            } else {
                $guard->forgetUser();
            }
        }
    }
}
