<?php

declare(strict_types=1);

namespace Capell\Core\Support\Process;

/**
 * Reads `php artisan list --format=json`. The text and raw formats leave hidden
 * commands out, and most Capell commands are hidden, so never probe with those.
 * Output that cannot be read is not proof that a command is missing.
 */
final class ArtisanCommandList
{
    public static function isMissing(string $command, string $output): bool
    {
        $decoded = json_decode($output, true);

        if (! is_array($decoded) || ! is_array($decoded['commands'] ?? null)) {
            return false;
        }

        // The JSON descriptor includes hidden commands. Namespace command
        // lists also include aliases, which are valid Artisan command names.
        $names = [];

        foreach ($decoded['commands'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['name'] ?? null)) {
                return false;
            }

            $names[] = $entry['name'];
        }

        $namespaces = $decoded['namespaces'] ?? [];

        if (! is_array($namespaces)) {
            return false;
        }

        foreach ($namespaces as $namespace) {
            if (! is_array($namespace) || ! is_array($namespace['commands'] ?? null)) {
                return false;
            }

            $names = [...$names, ...$namespace['commands']];
        }

        return ! in_array($command, $names, true);
    }
}
