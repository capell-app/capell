<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Filament\Widgets\Widget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use WeakMap;

/**
 * The dashboard loads its visible widgets together in one request, so a widget that throws
 * while rendering would otherwise fail the whole request and blank every panel. Each Filament
 * widget that throws while mounting, loading or rendering reports the exception and shows a
 * short failed state in its own place, so the other widgets still render.
 */
final class ContainWidgetRenderFailure
{
    public const string PATH_KEY = '__capellContainedWidgetPath';

    /** @var WeakMap<Widget, true>|null */
    private static ?WeakMap $failed = null;

    /**
     * A widget that throws while mounting or loading reports the exception and renders its
     * failed state; the exception stops there.
     */
    public static function contain(mixed $component, Throwable $throwable, callable $stopPropagation): void
    {
        if (! $component instanceof Widget || self::belongsToTheRequest($throwable)) {
            return;
        }

        report($throwable);
        $stopPropagation();

        self::$failed ??= new WeakMap;
        self::$failed[$component] = true;
    }

    public static function apply(mixed $component, mixed $view): void
    {
        if (! $component instanceof Widget || ! $view instanceof View) {
            return;
        }

        if (isset(self::$failed[$component])) {
            $view->setPath(view()->getFinder()->find('capell-admin::widgets.failed'));

            return;
        }

        $path = $view->getPath();

        $view->setPath(view()->getFinder()->find('capell-admin::widgets.contained'));
        $view->with(self::PATH_KEY, $path);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function render(string $path, array $data): string
    {
        try {
            return view()->file($path, Arr::except($data, [self::PATH_KEY, '__env', 'app']))->render();
        } catch (Throwable $throwable) {
            report($throwable);

            return view('capell-admin::widgets.failed')->render();
        }
    }

    /**
     * Access denials, missing records and validation errors are answers to the request, not
     * widget failures, so they still reach Livewire.
     */
    private static function belongsToTheRequest(Throwable $throwable): bool
    {
        return $throwable instanceof HttpExceptionInterface
            || $throwable instanceof AuthorizationException
            || $throwable instanceof ValidationException
            || $throwable instanceof HttpResponseException;
    }
}
