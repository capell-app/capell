<?php

declare(strict_types=1);

namespace Capell\Admin\Exceptions;

use GuzzleHttp\Exception\RequestException;
use RuntimeException;
use Throwable;

/** Says that Slack did not take a message, without the address it was sent to: that address is a secret. */
final class SlackDeliveryFailedException extends RuntimeException
{
    public static function because(Throwable $cause): self
    {
        $status = $cause instanceof RequestException ? $cause->getResponse()?->getStatusCode() : null;

        // The cause is left out on purpose. Its text and its request hold the address, and both would be logged.
        return new self($status === null
            ? sprintf('Slack could not be reached (%s).', class_basename($cause))
            : sprintf('Slack answered with the status %d.', $status));
    }

    public static function answered(int $status): self
    {
        return new self(sprintf('Slack answered with the status %d.', $status));
    }

    public static function notConnected(): self
    {
        return new self('Slack is not connected.');
    }
}
