<?php

declare(strict_types=1);

namespace Spatie\Activitylog\Support;

/** The parts of version 5 that a version 4 model meets; the lock file holds version 4. */
class LogOptions
{
    public bool $logEmptyChanges = true;

    /** @var list<string> */
    public array $logAttributes = [];

    public static function defaults(): self
    {
        return new self;
    }

    public function logAll(): self
    {
        $this->logAttributes = ['*'];

        return $this;
    }

    public function dontLogEmptyChanges(): self
    {
        $this->logEmptyChanges = false;

        return $this;
    }

    public function logEmptyChanges(): self
    {
        $this->logEmptyChanges = true;

        return $this;
    }
}
