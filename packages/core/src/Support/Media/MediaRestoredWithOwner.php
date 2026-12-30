<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Illuminate\Container\Attributes\Scoped;

/**
 * Counts the files that came back with their record in this request, so the person who restored it can be told.
 *
 * @internal
 */
#[Scoped]
final class MediaRestoredWithOwner
{
    private int $count = 0;

    public function add(int $files): void
    {
        $this->count += $files;
    }

    /** The files not yet told about. */
    public function take(): int
    {
        $count = max(0, $this->count);
        $this->count = 0;

        return $count;
    }
}
