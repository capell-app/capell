<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\LatePanels;

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\Panels\LatePanels;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/** Notes what a job of a queue worker sees: whether the panels wait, and the address of an admin page if it asks. */
final class WriteAdminLinkJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 1;

    public function __construct(private readonly bool $asks) {}

    public function handle(): void
    {
        $waited = resolve(LatePanels::class)->isWaiting();
        $seen = ['waited' => $waited, 'address' => $this->asks ? PageResource::getUrl() : null];

        file_put_contents(storage_path('jobs.log'), json_encode($seen, JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND);
    }

    public function failed(?Throwable $exception): void
    {
        file_put_contents(storage_path('jobs.log'), json_encode(['failed' => $exception?->getMessage()], JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND);
    }
}
