<?php

declare(strict_types=1);

namespace Capell\Admin\Support\SlowPages;

use Capell\Core\Contracts\Diagnostics\NamesRequestSubject;
use Capell\Core\Data\Diagnostics\RequestSubjectData;
use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Capell\Core\Support\SlowPages\ComponentUpdate;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Override;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Names a screen of the admin by its route, also for a save or another action on it. The record it was about is left out. */
final readonly class AdminScreenRequestSubject implements NamesRequestSubject
{
    private const array ADMIN_ROUTES = ['filament.', 'capell-admin.', 'capell.admin.'];

    public function __construct(private Router $router) {}

    #[Override]
    public function subject(Request $request, Response $response): ?RequestSubjectData
    {
        $route = $request->route();
        $update = $response->isSuccessful() ? ComponentUpdate::from($request) : null;

        if ($update instanceof ComponentUpdate) {
            $route = $update->path === null ? null : $this->screenAt($request, $update->path);
        }

        if (! $route instanceof Route || ! Str::startsWith((string) $route->getName(), self::ADMIN_ROUTES)) {
            return null;
        }

        return new RequestSubjectData(
            kind: SlowPageKind::Admin,
            name: (string) $route->getName(),
            label: Str::start($route->uri(), '/'),
            isUpdate: $update instanceof ComponentUpdate || ! $request->isMethodSafe(),
        );
    }

    private function screenAt(Request $request, string $path): ?Route
    {
        try {
            return $this->router->getRoutes()->match(Request::create($request->getSchemeAndHttpHost() . '/' . ltrim($path, '/')));
        } catch (HttpExceptionInterface) {
            return null;
        }
    }
}
