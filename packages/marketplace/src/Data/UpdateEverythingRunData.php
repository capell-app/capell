<?php

declare(strict_types=1);

namespace Capell\Marketplace\Data;

use Capell\Marketplace\Enums\UpdateEverythingCopy;
use Capell\Marketplace\Enums\UpdateEverythingStage;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Spatie\LaravelData\Data;

/** One run of Update everything, as it is stored in its file. */
final class UpdateEverythingRunData extends Data
{
    /**
     * @param  list<array{name: string, from: string|null, to: string|null}>  $changes
     * @param  list<array{name: string, stays: string, exists: string}>  $heldBack
     * @param  array<string, array{url: string, status: int}>  $pages  How the home page and the admin answered before.
     * @param  bool  $packagesInPlace  Whether the last Composer run of this update finished.
     * @param  list<string>  $notes  Translation keys of what went wrong without stopping the update.
     */
    public function __construct(
        public string $id,
        public UpdateEverythingStatus $status,
        public int|string $userId,
        public UpdateEverythingCopy $copy,
        public ?UpdateEverythingStage $stage = null,
        public array $changes = [],
        public array $heldBack = [],
        public array $pages = [],
        public ?string $secret = null,
        public ?string $copyLocation = null,
        public bool $databaseChanged = false,
        public bool $packagesInPlace = false,
        public bool $continueRequested = false,
        public int $starts = 0,
        public ?string $reason = null,
        public ?string $detail = null,
        public ?string $command = null,
        public array $notes = [],
        public ?int $updatedAt = null,
    ) {}
}
