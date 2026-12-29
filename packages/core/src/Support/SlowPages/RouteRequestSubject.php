<?php

declare(strict_types=1);

namespace Capell\Core\Support\SlowPages;

use Capell\Core\Contracts\Diagnostics\NamesRequestSubject;
use Capell\Core\Data\Diagnostics\RequestSubjectData;
use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Override;
use Symfony\Component\HttpFoundation\Response;

/** Names a request by its route when nobody knows it better. The address itself may hold a token or a name, so only its pattern is used. */
final class RouteRequestSubject implements NamesRequestSubject
{
    public const string NOT_FOUND = 'not-found';

    public const string WITHOUT_ROUTE = 'without-route';

    /** Followed by the name of the component. */
    public const string COMPONENT = 'component:';

    #[Override]
    public function subject(Request $request, Response $response): RequestSubjectData
    {
        if ($response->getStatusCode() === Response::HTTP_NOT_FOUND) {
            return new RequestSubjectData(SlowPageKind::Visitor, self::NOT_FOUND, 'addresses that do not exist');
        }

        $route = $request->route();

        if (! $route instanceof Route) {
            return new RequestSubjectData(SlowPageKind::Visitor, self::WITHOUT_ROUTE, 'answers without a page');
        }

        $component = $response->isSuccessful() ? ComponentUpdate::from($request) : null;

        if ($component instanceof ComponentUpdate) {
            return new RequestSubjectData(SlowPageKind::Visitor, self::COMPONENT . $component->name, $component->name, isUpdate: true);
        }

        $pattern = Str::start($route->uri(), '/');
        $name = $route->getName();

        return new RequestSubjectData(
            kind: SlowPageKind::Visitor,
            name: is_string($name) && $name !== '' && ! str_starts_with($name, 'generated::') ? $name : $pattern,
            label: $pattern,
            isUpdate: ! $request->isMethodSafe(),
        );
    }
}
