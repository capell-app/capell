<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use RuntimeException;

/** Says in words for the person who uploaded it why a captions file is not taken. */
final class CaptionsFileRefusedException extends RuntimeException
{
    public static function tooLarge(): self
    {
        return new self((string) __('capell::message.captions_too_large'));
    }

    public static function unreadable(): self
    {
        return new self((string) __('capell::message.captions_unreadable'));
    }

    public static function unsafe(int $line): self
    {
        return new self((string) __('capell::message.captions_unsafe', ['line' => $line]));
    }
}
