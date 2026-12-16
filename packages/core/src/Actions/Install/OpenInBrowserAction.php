<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Opens an address in the default browser after a short delay, so a server started straight afterwards
 * has time to answer. The caller keeps the returned process for as long as the browser may still be opening.
 */
final class OpenInBrowserAction
{
    use AsFake;
    use AsObject;

    public function handle(string $url, int $delaySeconds = 2): InvokedProcess
    {
        return Process::start([
            'sh',
            '-c',
            'sleep "$1"; if command -v open >/dev/null 2>&1; then open "$2"; elif command -v xdg-open >/dev/null 2>&1; then xdg-open "$2"; fi',
            'capell-open',
            (string) $delaySeconds,
            $url,
        ]);
    }
}
