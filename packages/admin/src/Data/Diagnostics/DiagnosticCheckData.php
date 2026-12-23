<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Diagnostics;

use Spatie\LaravelData\Data;

final class DiagnosticCheckData extends Data
{
    public function __construct(
        public readonly string $status,
        public readonly string $label,
        public readonly string $detail,
        public readonly ?string $remediation = null,
        public readonly ?string $path = null,
        public readonly ?string $generatedAt = null,
        public readonly ?string $fixUrl = null,
    ) {}

    /** Passes on Site health: a green check, or a page the cache answered. */
    public function passes(): bool
    {
        return in_array($this->status, ['green', 'HIT'], true);
    }

    /** Fails on Site health: a red check, or a page the cache was passed over for. */
    public function fails(): bool
    {
        return in_array($this->status, ['red', 'BYPASS'], true);
    }

    public function isGreen(): bool
    {
        return $this->status === 'green';
    }

    public function isRed(): bool
    {
        return $this->status === 'red';
    }
}
