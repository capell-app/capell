<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Routing;

use Illuminate\Routing\Route;

/** A route collection in which some routes, such as those of the admin panels, are made when somebody first reads them. */
interface ListsRoutesAddedSoFar
{
    /**
     * Every route except the ones that are, or were, made late. Asking for these makes nothing.
     *
     * @return list<Route>
     */
    public function routesAddedSoFar(): array;
}
