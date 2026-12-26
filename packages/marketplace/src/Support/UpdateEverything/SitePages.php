<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Asks the home page and the admin over the web, the way a visitor does. */
class SitePages
{
    private const string BYPASS_COOKIE = 'laravel_maintenance';

    /** @return array<string, array{url: string, status: int}> A status of 0 says that nothing answered. */
    public function ask(?string $secret = null): array
    {
        $answers = [];

        foreach ($this->addresses() as $name => $url) {
            $answers[$name] = ['url' => $url, 'status' => $this->status($url, $secret)];
        }

        return $answers;
    }

    /**
     * @param  array<string, array{url: string, status: int}>  $answers
     * @param  array<string, array{url: string, status: int}>  $before
     * @return list<string> The addresses that do not answer as they should.
     */
    public function broken(array $answers, array $before = []): array
    {
        $broken = [];

        foreach ($answers as $name => $answer) {
            $status = $answer['status'];

            // A page that asked for a password or was missing before may do so again.
            if ($status === 0 || $status >= 500 || ($status >= 400 && $before !== [] && $status !== ($before[$name]['status'] ?? null))) {
                $broken[] = sprintf('%s (%s)', $answer['url'], $status === 0 ? '-' : $status);
            }
        }

        return $broken;
    }

    /** @return array<string, string> */
    private function addresses(): array
    {
        $panel = Filament::getPanel(AdminPanelEntrypoint::panel());

        return [
            'home' => url('/'),
            'admin' => $panel?->getLoginUrl() ?? url($panel?->getPath() ?? 'admin'),
        ];
    }

    private function status(string $url, ?string $secret): int
    {
        try {
            // capell-security-scan: raw-http asks this application's own addresses, which may be private; redirects are not followed.
            return Http::timeout(20)
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->when($secret !== null, static fn (PendingRequest $request): PendingRequest => $request->withHeaders([
                    'Cookie' => self::BYPASS_COOKIE . '=' . rawurlencode((string) MaintenanceModeBypassCookie::create((string) $secret)->getValue()),
                ]))
                ->get($url)
                ->status();
        } catch (Throwable) {
            return 0;
        }
    }
}
