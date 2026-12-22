<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Transfers;

use Capell\Admin\Enums\RouteOwnershipEnum;
use Capell\Admin\Enums\TransferDownloadEnum;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Support\PanelOwnership;
use Capell\Admin\Support\Transfers\TransferOrigin;
use Capell\Admin\Support\Transfers\TransferOrigins;
use Capell\Core\Enums\Install\InstallMode;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\URL;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serve Filament's export and import downloads through the panel each record was started in. The
 * global route sends the visitor on to that panel's own copy of the route, on the host that served
 * the record, which runs the panel's whole stack and package security. A panel's copy serves only
 * the records that panel started, and a record with no provable origin is refused. In an embedded
 * install the host has panels and exports of its own, so a download that was not started in a Capell
 * panel is served exactly as Filament would serve it, under Filament's own download authentication. A signed-out visitor on
 * the global route is sent to sign in without the record being looked up, so it cannot reveal which exist.
 */
final class ServeTransferDownloadAction
{
    use AsFake;
    use AsObject;

    public function handle(Request $request, TransferDownloadEnum $download, string $key): Response
    {
        // The route's recorded ownership decides what serves the request: a panel's own copy of the download, or
        // Filament's public global route, which only sends the visitor on. It is read before the record, so
        // nothing else answers differently for a record that exists.
        $route = $request->route();
        $ownership = $route instanceof Route ? PanelOwnership::of($route) : null;
        $kind = $ownership?->kind;
        abort_unless($kind === RouteOwnershipEnum::Panel || $kind === RouteOwnershipEnum::Public, 404);

        // Embedded, the global route is also the host's: a download not started in a Capell panel is Filament's.
        if ($kind === RouteOwnershipEnum::Public && InstallMode::isEmbedded() && ! $this->startedInCapellPanel($download, $key)) {
            return $this->serveAsFilament($request, $download, $key);
        }

        // A signed-out visitor on the public route is sent to sign in before the record is looked up, so every
        // download, real or not, gets the same answer and the route cannot be used to find out which exist.
        // Once signed in, the same link brings them back here and on to the panel the record was started in.
        if ($kind === RouteOwnershipEnum::Public && ! $this->isSignedIn()) {
            return $this->signIn();
        }

        // Only a record started in a panel Capell still extends can be tied to a security stack. Any other,
        // including one started before origins were recorded, is refused with the way to recover.
        $origin = resolve(TransferOrigins::class)->originFor($download, $key);
        $panel = $origin instanceof TransferOrigin ? resolve(InstalledPanelRuntime::class)->capellPanel($origin->panel) : null;
        abort_unless($origin instanceof TransferOrigin && $panel instanceof Panel, 403, __('capell-admin::message.transfer_origin_unknown'));

        if ($kind === RouteOwnershipEnum::Panel) {
            // A panel's copy serves only the records that panel started, on the host and port they were started on.
            abort_unless($ownership->panel === $panel->getId() && $request->getHttpHost() === $origin->host, 404);

            return $this->serveWithFilament($request, $download, $key);
        }

        return redirect()->away($this->panelUrl($request, $download, $key, $panel, $origin->host));
    }

    /**
     * Whether the visitor can be tied to a Capell panel's download: signed in to one, with a record whose
     * recorded origin is a panel Capell still extends. A signed-out visitor is not looked up, so the answer
     * never depends on which records exist; Filament's own authentication then decides.
     */
    private function startedInCapellPanel(TransferDownloadEnum $download, string $key): bool
    {
        if (! $this->isSignedIn()) {
            return false;
        }

        $origin = resolve(TransferOrigins::class)->originFor($download, $key);

        return $origin instanceof TransferOrigin && resolve(InstalledPanelRuntime::class)->capellPanel($origin->panel) instanceof Panel;
    }

    /** Filament's download as it runs outside Capell: its authentication on the signed link's guard, then its controller. */
    private function serveAsFilament(Request $request, TransferDownloadEnum $download, string $key): Response
    {
        $response = resolve(Pipeline::class)
            ->send($request)
            ->through([TransferDownloadEnum::FILAMENT_DOWNLOAD_AUTHENTICATION])
            ->then(fn (Request $request): Response => $this->serveWithFilament($request, $download, $key));

        return $response instanceof Response ? $response : response($response);
    }

    /** Whether the visitor is signed in to any panel Capell extends, through that panel's own guard. */
    private function isSignedIn(): bool
    {
        $runtime = resolve(InstalledPanelRuntime::class);
        $guards = [];
        foreach (array_keys(Filament::getPanels()) as $id) {
            $panel = $runtime->capellPanel((string) $id);
            if ($panel instanceof Panel) {
                $guards[$panel->getAuthGuard()] = true;
            }
        }

        return array_any(array_keys($guards), static fn (string $guard): bool => auth()->guard($guard)->check());
    }

    /**
     * Send a signed-out visitor to the Capell admin panel's sign-in, which returns them to this link once they
     * have signed in. Without that sign-in page there is nowhere to send them, so the link is refused.
     */
    private function signIn(): Response
    {
        $panel = resolve(InstalledPanelRuntime::class)->capellPanel(AdminPanelEntrypoint::panel());
        abort_unless($panel instanceof Panel && $panel->hasLogin(), 403, __('capell-admin::message.transfer_sign_in_required'));

        return redirect()->guest((string) $panel->getLoginUrl());
    }

    /** The absolute URL of the panel's own copy of the download, on the host that served the record. */
    private function panelUrl(Request $request, TransferDownloadEnum $download, string $key, Panel $panel, string $host): string
    {
        $hostname = (string) parse_url('//' . $host, PHP_URL_HOST);
        $domains = array_values($panel->getDomains());
        abort_unless($domains === [] || in_array($hostname, $domains, true), 403, __('capell-admin::message.transfer_origin_unknown'));
        // Panels on several domains name each domain's routes.
        $name = 'filament.' . $panel->getId() . '.' . (count($domains) > 1 ? $hostname . '.' : '') . $download->panelRouteName();
        $parameters = [...Arr::except($request->query(), ['signature', 'expires']), $download->parameter() => $key];

        // Filament checks the signature of the relative URL, so the path is signed and the recorded host prefixed.
        // Only a URL Filament signed is signed again for the panel, carrying the same expiry.
        if ($request->hasValidSignature(absolute: false)) {
            $expires = $request->query('expires');
            $path = URL::signedRoute($name, $parameters, is_numeric($expires) ? Date::createFromTimestamp((int) $expires) : null, absolute: false);
        } else {
            $path = URL::route($name, $parameters, absolute: false);
        }

        return $request->getScheme() . '://' . $host . $path;
    }

    private function serveWithFilament(Request $request, TransferDownloadEnum $download, string $key): Response
    {
        $model = resolve($download->model());
        $record = $model instanceof Model ? $model->resolveRouteBinding($key) : null;
        abort_unless($record instanceof Model, 404);

        $response = resolve($download->filamentController())($request, $record);

        return $response instanceof Response ? $response : response($response);
    }
}
