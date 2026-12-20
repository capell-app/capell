<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Closure;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use WeakMap;

/**
 * The dashboard loads its visible widgets together in one request, so a widget that throws
 * would otherwise fail the whole request and blank every panel. A widget that throws while
 * mounting, loading or rendering reports the exception once and shows a short failed state in
 * its own place; a widget action that throws keeps the panel and says the action did not work.
 * The other widgets still render.
 */
final class ContainWidgetRenderFailure
{
    public const string PATH_KEY = '__capellContainedWidgetPath';

    private const string LAZY_LOAD = '__lazyLoad';

    /** @var WeakMap<Widget, true>|null */
    private static ?WeakMap $failed = null;

    /** @var WeakMap<Widget, string>|null */
    private static ?WeakMap $calling = null;

    private static int $rendering = 0;

    /**
     * Livewire's exception hook: covers mount(), the lazy load and widget actions. Exceptions
     * from render() are left to ContainedHandleComponents, which can still return a view.
     */
    public static function contain(mixed $component, Throwable $throwable, callable $stopPropagation): void
    {
        if (! $component instanceof Widget || self::$rendering > 0 || self::belongsToTheRequest($throwable)) {
            return;
        }

        $stopPropagation();

        // A widget that has already failed often throws again from its next hook; one report is enough.
        if (self::hasFailed($component)) {
            return;
        }

        report($throwable);

        $method = self::$calling[$component] ?? null;

        if ($method !== null && $method !== self::LAZY_LOAD) {
            Notification::make()
                ->title(__('capell-admin::dashboard.widget_action_failed'))
                ->danger()
                ->send();

            return;
        }

        self::markFailed($component);
    }

    /**
     * Livewire's call hook: remembers which method a widget is running while it runs.
     */
    public static function calling(mixed $component, mixed $method): ?Closure
    {
        if (! $component instanceof Widget || ! is_string($method)) {
            return null;
        }

        self::$calling ??= new WeakMap;
        self::$calling[$component] = $method;

        return static function () use ($component): void {
            unset(self::$calling[$component]);
        };
    }

    /**
     * Reports a render failure and marks the widget failed. Returns false when the exception
     * is not the widget's to contain.
     */
    public static function fail(mixed $component, Throwable $throwable): bool
    {
        if (! $component instanceof Widget || self::belongsToTheRequest($throwable)) {
            return false;
        }

        report($throwable);
        self::markFailed($component);

        return true;
    }

    public static function hasFailed(mixed $component): bool
    {
        return $component instanceof Widget && isset(self::$failed[$component]);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function whileRendering(Closure $callback): mixed
    {
        self::$rendering++;

        try {
            return $callback();
        } finally {
            self::$rendering--;
        }
    }

    /**
     * Livewire's render hook: Blade errors in a widget's view render its failed state too.
     */
    public static function apply(mixed $component, mixed $view): void
    {
        if (! $component instanceof Widget || ! $view instanceof View || self::hasFailed($component)) {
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
            throw_if(self::belongsToTheRequest($throwable), $throwable);

            report($throwable);

            return view('capell-admin::widgets.failed')->render();
        }
    }

    /**
     * Livewire's flush-state hook: drops everything held for the request that just ended.
     */
    public static function flush(): void
    {
        self::$failed = null;
        self::$calling = null;
        self::$rendering = 0;
    }

    private static function markFailed(Widget $component): void
    {
        self::$failed ??= new WeakMap;
        self::$failed[$component] = true;
    }

    /**
     * Access denials, missing records and validation errors are answers to the request, not
     * widget failures, so they still reach Livewire.
     */
    private static function belongsToTheRequest(Throwable $throwable): bool
    {
        return $throwable instanceof HttpExceptionInterface
            || $throwable instanceof AuthorizationException
            || $throwable instanceof RecordsNotFoundException
            || $throwable instanceof ValidationException
            || $throwable instanceof HttpResponseException;
    }
}
