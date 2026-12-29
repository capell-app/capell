<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Diagnostics;

use Spatie\LaravelData\Data;

final class DiagnosticCheckData extends Data
{
    /** A part nobody uses on this site. */
    public const string NOT_CONFIGURED = 'not_configured';

    /** A value that could not be read, or has not been read yet. */
    public const string NOT_MEASURED = 'not_measured';

    /** A fact or a tip: the site works as it is. */
    public const string NOTE = 'note';

    public function __construct(
        public readonly string $status,
        public readonly string $label,
        public readonly string $detail,
        public readonly ?string $remediation = null,
        public readonly ?string $path = null,
        public readonly ?string $generatedAt = null,
        public readonly ?string $fixUrl = null,
        /** What the link to $fixUrl says; “Fix it” when left out. */
        public readonly ?string $fixLabel = null,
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

    /** Says something, but leaves the owner nothing they need to do. Every status it does not know still needs attention. */
    public function isNote(): bool
    {
        return in_array($this->status, [self::NOT_CONFIGURED, self::NOT_MEASURED, self::NOTE], true);
    }

    public function needsAttention(): bool
    {
        return ! $this->passes() && ! $this->fails() && ! $this->isNote();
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
