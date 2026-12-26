<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

/** Reads what Composer says it would change in the lock file. */
final class ComposerChanges
{
    /** @return list<array{name: string, from: string|null, to: string|null}> */
    public static function parse(string $output): array
    {
        $changes = [];
        $inLockFile = false;

        foreach (explode("\n", str_replace("\r\n", "\n", $output)) as $line) {
            if (str_starts_with($line, 'Lock file operations:')) {
                $inLockFile = true;

                continue;
            }

            // The same packages follow once more as what is done in vendor.
            if (str_starts_with($line, 'Installing dependencies from lock file') || str_starts_with($line, 'Package operations:')) {
                $inLockFile = false;
            }

            if (! $inLockFile) {
                continue;
            }

            if (preg_match('/^\s+- (Locking|Upgrading|Downgrading|Removing) (\S+) \((?:(.+) => )?(.+)\)$/', $line, $match) !== 1) {
                continue;
            }

            $changes[] = [
                'name' => $match[2],
                'from' => $match[1] === 'Removing' ? $match[4] : ($match[3] !== '' ? $match[3] : null),
                'to' => $match[1] === 'Removing' ? null : $match[4],
            ];
        }

        usort($changes, static fn (array $first, array $second): int => [! str_starts_with($first['name'], 'capell-app/'), $first['name']]
            <=> [! str_starts_with($second['name'], 'capell-app/'), $second['name']]);

        return $changes;
    }
}
