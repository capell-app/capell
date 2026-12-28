<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Middleware;

use Capell\Core\Exceptions\ThemeNotFoundException;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Actions\RecordNotFoundRequestAction;
use Capell\Frontend\Actions\RenderFallbackPublicViewAction;
use Capell\Frontend\Actions\RenderFrontendUnavailableResponseAction;
use Capell\Frontend\Contracts\FrontendKernelInterface;
use Capell\Frontend\Support\Cache\RenderedModelChangeLog;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Capell\Frontend\Support\Render\PastLastPageResponse;
use Capell\Frontend\Support\State\FrontendState;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ResolveFrontendMiddleware
{
    public function __construct(
        private readonly FrontendKernelInterface $kernel,
        private readonly FrontendState $state,
        private readonly FrontendLocaleScope $localeScope,
    ) {}

    public function handle(Request $request, Closure $next): Response|RedirectResponse
    {
        return resolve(RenderedModelChangeLog::class)->whileServing(fn (): Response|RedirectResponse => $this->serve($request, $next));
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private function serve(Request $request, Closure $next): Response|RedirectResponse
    {
        $this->localeScope->restore();
        $this->state->reset();

        // Livewire notes for the whole process that its script and styles are written. Each page writes its own.
        $livewireAssets = resolve(FrontendAssets::class);
        $livewireAssets->hasRenderedScripts = false;
        $livewireAssets->hasRenderedStyles = false;

        // The site locale must not outlive this request. app()->terminating()
        // is not guaranteed to run — it does not fire under the test kernel, and
        // a leaked Carbon locale silently changes locale-dependent values such
        // as the first day of the week for everything that runs afterwards. The
        // response body is already rendered by the time the stack unwinds, so
        // restoring here is both safe and deterministic.
        try {
            try {
                $response = $this->resolve($request, $next);
            } catch (NotFoundHttpException $notFoundHttpException) {
                $this->countNotFound($request);

                throw $notFoundHttpException;
            }

            if ($response->getStatusCode() === Response::HTTP_NOT_FOUND) {
                $this->countNotFound($request);
            }

            // Not counted: the address itself is a page that is there.
            PastLastPageResponse::applyTo($request, $response);

            return $response;
        } finally {
            $this->localeScope->restore();
        }
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private function resolve(Request $request, Closure $next): Response|RedirectResponse
    {
        try {
            $result = $this->kernel->bootstrap($request);
        } catch (NotFoundHttpException $notFoundHttpException) {
            $fallbackResponse = $this->fallbackViewResponse($request);

            if ($fallbackResponse instanceof Response) {
                return $fallbackResponse;
            }

            throw $notFoundHttpException;
        } catch (ThemeNotFoundException) {
            return RenderFrontendUnavailableResponseAction::run((string) __('capell-frontend::errors.theme_unavailable'));
        }

        if ($result->isRedirect() && $result->redirect instanceof RedirectResponse) {
            return $result->redirect;
        }

        if ($result->isError()) {
            $status = $result->error?->status;
            $message = $result->error?->message;

            if ($status === 404) {
                $fallbackResponse = $this->fallbackViewResponse($request);

                if ($fallbackResponse instanceof Response) {
                    return $fallbackResponse;
                }
            }

            throw_if($status === 404, NotFoundHttpException::class, $message);

            throw new HttpException($status, $message);
        }

        return $next($request);
    }

    /**
     * Every public not-found answer passes here once, whether the site's not-found page
     * rendered it, the plain fallback view did, or the framework will (a thrown not-found
     * when custom error pages are off), so each is counted exactly once. Only a request whose
     * site and language were resolved can be counted.
     */
    private function countNotFound(Request $request): void
    {
        $site = $this->state->site();
        $language = $this->state->language();
        $relativePath = $this->state->relativePath();

        if ($site instanceof Site && $language instanceof Language && $relativePath !== null) {
            resolve(RecordNotFoundRequestAction::class)->execute($request, $site, $language, $relativePath);
        }
    }

    private function fallbackViewResponse(Request $request): ?Response
    {
        return RenderFallbackPublicViewAction::run($request);
    }
}
