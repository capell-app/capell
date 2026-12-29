<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Responses;

use Capell\Admin\Filament\Pages\AdminProblemPage;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Core\Enums\Install\InstallMode;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Http\Request;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Features\SupportScriptsAndAssets\SupportScriptsAndAssets;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders "access denied" and "not found" inside the admin, keeping the sidebar and
 * search, for a signed-in person on an admin screen. Anything else (Livewire updates,
 * JSON, guests, other panels, the public site) falls through to the stock error page.
 * An embedded install keeps the host's own error pages: the admin panel there is the
 * host's, and Capell does not read the host's roles or name its accounts.
 */
final class RenderAdminProblemPage
{
    public function __invoke(HttpExceptionInterface $exception, Request $request): ?Response
    {
        $status = $exception->getStatusCode();

        if (InstallMode::isEmbedded() || ! in_array($status, [403, 404], true) || ! $this->isAdminScreenRequest($request)) {
            return null;
        }

        $panel = Filament::getPanel(AdminPanelEntrypoint::PANEL, isStrict: false);
        $user = Filament::auth()->user();

        if (! $panel instanceof Panel || ! $user instanceof FilamentUser || ! $user->canAccessPanel($panel)) {
            return null;
        }

        try {
            $request->attributes->set(AdminProblemPage::STATUS_ATTRIBUTE, $status);
            $response = app()->call([new AdminProblemPage, '__invoke']);

            if ($response instanceof Response) {
                $this->addScripts($response);
            }
        } catch (Throwable) {
            return null;
        }

        return $response instanceof Response ? $response->setStatusCode($status) : null;
    }

    /** Livewire adds its scripts only to a page that answers 200, and without them the admin's layout stays invisible. */
    private function addScripts(Response $response): void
    {
        SupportScriptsAndAssets::processNonLivewireAssets();

        $response->setContent(SupportAutoInjectedAssets::injectAssets(
            (string) $response->getContent(),
            implode("\n", [...array_values(SupportScriptsAndAssets::getAssets()), FrontendAssets::styles()]),
            FrontendAssets::scripts(),
        ));
    }

    private function isAdminScreenRequest(Request $request): bool
    {
        if (! $request->isMethod('GET') || $request->expectsJson() || $request->hasHeader('X-Livewire')) {
            return false;
        }

        $routeName = $request->route()?->getName();

        return is_string($routeName) && str_starts_with($routeName, 'filament.' . AdminPanelEntrypoint::PANEL . '.');
    }
}
