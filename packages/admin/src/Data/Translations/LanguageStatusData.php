<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Translations;

use Capell\Admin\Enums\TranslationBoardStatus;

/** One language of a record in a list. The status is null where there is nothing to measure it against. */
final readonly class LanguageStatusData
{
    public function __construct(
        public string $name,
        public ?string $flag,
        public ?TranslationBoardStatus $status,
    ) {}

    public function needsLook(): bool
    {
        return $this->status instanceof TranslationBoardStatus && $this->status !== TranslationBoardStatus::Done;
    }

    public function isMissing(): bool
    {
        return $this->status === TranslationBoardStatus::Missing;
    }

    public function description(): string
    {
        return $this->status instanceof TranslationBoardStatus ? $this->name . ': ' . $this->status->label() : $this->name;
    }
}
