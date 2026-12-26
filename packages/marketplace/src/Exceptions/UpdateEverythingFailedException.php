<?php

declare(strict_types=1);

namespace Capell\Marketplace\Exceptions;

use RuntimeException;

/** A step of Update everything that did not work, with the reason the page explains and the words the tool used. */
final class UpdateEverythingFailedException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $detail = null,
    ) {
        parent::__construct(sprintf('Update everything stopped: %s', $reason));
    }
}
