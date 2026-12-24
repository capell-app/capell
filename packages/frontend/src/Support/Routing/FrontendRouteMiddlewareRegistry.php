<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Routing;

use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Enums\ExtensionContributionReceiptType;
use Capell\Frontend\Http\Middleware\RedirectExtraSlashes;
use Capell\Frontend\Http\Middleware\RefuseLivewireUpdatesWhileUnavailable;
use Capell\Frontend\Http\Middleware\RejectReservedFrontendDomains;
use Capell\Frontend\Http\Middleware\RejectReservedFrontendPaths;
use Capell\Frontend\Http\Middleware\SecurityResponseHeaders;

final class FrontendRouteMiddlewareRegistry
{
    /**
     * `frontend.language_detect` is declared here in the base list rather than
     * inserted by a provider, so its position cannot depend on boot order. It
     * must sit AFTER the reserved-domain and reserved-path rejections — those
     * requests have to 404 before any language logic considers them — and
     * BEFORE `web`: the HTML cache middleware runs after `web`, so a
     * header-driven redirect has to happen upstream of it, and the preference
     * cookie has to be attached to the response directly because
     * `AddQueuedCookiesToResponse` lives inside `web` and never runs when a
     * pre-`web` middleware short-circuits.
     *
     * @var list<class-string|string>
     */
    private array $middleware = [
        // Outermost, so rejections, redirects and cached responses carry the headers too.
        SecurityResponseHeaders::class,
        RejectReservedFrontendDomains::class,
        RejectReservedFrontendPaths::class,
        // Before `web`, so before stored pages are read: one address has one stored page.
        RedirectExtraSlashes::class,
        'frontend.language_detect',
        'web',
        'frontend.maintenance',
        RefuseLivewireUpdatesWhileUnavailable::class,
        'workspace.context',
        'frontend.resolve',
        'frontend.anonymous_cacheable_render',
    ];

    /**
     * @param  list<class-string|string>  $middleware
     */
    public function prepend(array $middleware): self
    {
        $this->middleware = $this->merge($middleware, $this->middleware);
        $this->receipt($middleware);

        return $this;
    }

    /**
     * @param  list<class-string|string>  $middleware
     */
    public function append(array $middleware): self
    {
        $this->middleware = $this->merge($this->middleware, $middleware);
        $this->receipt($middleware);

        return $this;
    }

    /**
     * @param  list<class-string|string>  $middleware
     */
    public function insertBefore(string $existingMiddleware, array $middleware): self
    {
        $position = array_search($existingMiddleware, $this->middleware, true);

        if ($position === false) {
            return $this->prepend($middleware);
        }

        $this->middleware = $this->merge(
            [
                ...array_slice($this->middleware, 0, $position),
                ...$middleware,
                ...array_slice($this->middleware, $position),
            ],
            [],
        );
        $this->receipt($middleware);

        return $this;
    }

    /**
     * @param  list<class-string|string>  $middleware
     */
    public function insertAfter(string $existingMiddleware, array $middleware): self
    {
        $position = array_search($existingMiddleware, $this->middleware, true);

        if ($position === false) {
            return $this->append($middleware);
        }

        $this->middleware = $this->merge(
            [
                ...array_slice($this->middleware, 0, $position + 1),
                ...$middleware,
                ...array_slice($this->middleware, $position + 1),
            ],
            [],
        );
        $this->receipt($middleware);

        return $this;
    }

    /**
     * @return list<class-string|string>
     */
    public function all(): array
    {
        return $this->middleware;
    }

    /**
     * @param  list<class-string|string>  $first
     * @param  list<class-string|string>  $second
     * @return list<class-string|string>
     */
    private function merge(array $first, array $second): array
    {
        return array_values(collect([...$first, ...$second])
            ->unique()
            ->values()
            ->all());
    }

    /** @param list<class-string|string> $middleware */
    private function receipt(array $middleware): void
    {
        if (! app()->bound(RecordsExtensionContributionReceipt::class)) {
            return;
        }

        $receipts = resolve(RecordsExtensionContributionReceipt::class);
        foreach ($middleware as $item) {
            $receipts->recordContribution(
                ExtensionContributionReceiptType::FrontendRouteMiddleware,
                'frontend-middleware:' . $item,
                $item,
                self::class,
                'frontend',
            );
        }
    }
}
