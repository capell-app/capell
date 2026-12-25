<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Override;

/**
 * The activity log's options under the names of its version 4, for a model written then. Version 5 renamed the class
 * and these two methods.
 */
final class EarlierLogOptions extends LogOptions
{
    #[Override]
    public static function defaults(): static
    {
        return new self;
    }

    #[Override]
    public function dontSubmitEmptyLogs(): static
    {
        return $this->named('dontLogEmptyChanges');
    }

    #[Override]
    public function submitEmptyLogs(): static
    {
        return $this->named('logEmptyChanges');
    }

    private function named(string $method): static
    {
        $this->{$method}();

        return $this;
    }
}
