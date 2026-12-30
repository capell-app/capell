<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;

final class PackageMigrationCleanupException extends RuntimeException implements TellsPeopleWhy
{
    /** @param list<string> $blockedPaths */
    public function __construct(public readonly array $blockedPaths, string $retryCommand)
    {
        parent::__construct(__('capell-core::extensions.migration_cleanup_blocked', [
            'paths' => implode(', ', $blockedPaths),
            'command' => $retryCommand,
        ]));
    }

    /** The files are named from the project folder: the rest of the path is the server's. */
    public function whyForPeople(): string
    {
        return str_replace(base_path() . '/', '', $this->getMessage());
    }
}
