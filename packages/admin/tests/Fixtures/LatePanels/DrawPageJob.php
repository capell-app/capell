<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\LatePanels;

use Capell\Admin\Support\Panels\LatePanels;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Request;
use Throwable;

/** Draws one address in a queue worker, as storing a page does, and notes the answer and whether the panels still wait. */
final class DrawPageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 1;

    public function __construct(private readonly string $address) {}

    public function handle(): void
    {
        $request = Request::create($this->address);
        app()->instance('request', $request);
        $response = resolve(Kernel::class)->handle($request);

        file_put_contents(storage_path('drawn.log'), json_encode([
            'address' => $this->address,
            'status' => $response->getStatusCode(),
            'waiting' => resolve(LatePanels::class)->isWaiting(),
        ], JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND);
    }

    public function failed(?Throwable $exception): void
    {
        file_put_contents(storage_path('drawn.log'), json_encode(['failed' => $exception?->getMessage()], JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND);
    }
}
