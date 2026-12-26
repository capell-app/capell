<?php

declare(strict_types=1);

namespace Capell\Marketplace\Actions\UpdateEverything;

use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Capell\Marketplace\Actions\EvaluateMarketplaceEnvironmentReadinessAction;
use Capell\Marketplace\Enums\MarketplaceReadinessStatus;
use Capell\Marketplace\Support\MarketplaceComposerChangePublisherRegistry;
use Capell\Marketplace\Support\MarketplaceComposerEnvironment;
use Capell\Marketplace\Support\UpdateEverything\DatabaseCopy;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingHost;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Why this site cannot update itself, as keys of the texts the page shows. An empty list means that it can.
 *
 * Stricter than installing one extension: a warning there is a no here, because this replaces Core on a live site.
 */
final class ListUpdateEverythingObstaclesAction
{
    use AsFake;
    use AsObject;

    /** A second vendor folder while Composer unpacks, and its downloads. */
    public const int DISK_BYTES = 1024 * 1024 * 1024;

    public const int MEMORY_BYTES = 512 * 1024 * 1024;

    /** Readiness checks where anything but a pass rules the update out. */
    private const array MUST_PASS = ['process_execution', 'release_root_writable', 'queue_worker', 'shared_cache', 'timeout_chain'];

    /** Readiness checks where a warning is about something else, for example a configured path that is not used. */
    private const array MUST_NOT_FAIL = ['php_binary'];

    public function __construct(
        private readonly UpdateEverythingHost $host,
        private readonly DatabaseCopy $copy,
    ) {}

    /** @return list<string> */
    public function handle(): array
    {
        $obstacles = [];

        foreach (EvaluateMarketplaceEnvironmentReadinessAction::run()->checks as $check) {
            $stands = match (true) {
                in_array($check->key, self::MUST_PASS, true) => $check->status !== MarketplaceReadinessStatus::Pass,
                in_array($check->key, self::MUST_NOT_FAIL, true) => $check->failed(),
                // Missing altogether is a warning here, and so is a wrong path beside a Composer that works.
                $check->key === 'composer_binary' => ! $this->composerIsThere(),
                default => false,
            };

            if ($stands) {
                $obstacles[] = $check->key;
            }
        }

        if (resolve(MarketplaceComposerChangePublisherRegistry::class)->first() !== null) {
            $obstacles[] = 'deployment';
        }

        if ($this->host->keepsOldCode()) {
            $obstacles[] = 'old_code';
        }

        $disk = $this->host->freeDiskBytes();

        if ($disk !== null && $disk < self::DISK_BYTES + 2 * $this->copy->bytes()) {
            $obstacles[] = 'disk';
        }

        if (! $this->memorySuffices()) {
            $obstacles[] = 'memory';
        }

        return $obstacles;
    }

    private function composerIsThere(): bool
    {
        return resolve(RuntimeBinaryResolver::class)->composerOrNull() !== null;
    }

    private function memorySuffices(): bool
    {
        $available = $this->host->availableMemoryBytes();
        $limit = ini_parse_quantity(new MarketplaceComposerEnvironment()->memoryLimit());

        return ($available === null || $available >= self::MEMORY_BYTES)
            && ($limit <= 0 || $limit >= self::MEMORY_BYTES);
    }
}
