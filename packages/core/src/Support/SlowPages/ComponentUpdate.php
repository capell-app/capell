<?php

declare(strict_types=1);

namespace Capell\Core\Support\SlowPages;

use Illuminate\Http\Request;

/** The screen part an update request was for, and the path of the page it stands on. Only read once the request succeeded, so its signature was checked. */
final readonly class ComponentUpdate
{
    private function __construct(
        public string $name,
        public ?string $path,
    ) {}

    public static function from(Request $request): ?self
    {
        $route = $request->route();
        $routeName = is_object($route) ? $route->getName() : null;

        if (! is_string($routeName) || ! str_ends_with($routeName, 'livewire.update')) {
            return null;
        }

        $snapshot = $request->input('components.0.snapshot');
        $memo = is_string($snapshot) ? data_get(json_decode($snapshot, true), 'memo') : null;
        $name = data_get($memo, 'name');
        $path = data_get($memo, 'path');

        if (! is_string($name) || preg_match('/^[\w.:\-\\\\]{1,150}$/', $name) !== 1) {
            return null;
        }

        return new self($name, is_string($path) ? $path : null);
    }
}
