<?php

declare(strict_types=1);

namespace Capell\Core\Support\Assets;

use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use InvalidArgumentException;

/**
 * The finished stylesheets the installed packages bring, by the source entry each one stands in for.
 *
 * A site without Node.js cannot build that entry itself, so it serves the finished file. When two packages bring
 * one for the same entry, the higher priority wins: a package that knows more views than Core made the fuller file.
 *
 * @extends AbstractKeyedRegistry<array{file: string, priority: int}>
 */
final class FinishedStylesheetRegistry extends AbstractKeyedRegistry
{
    public function register(string $entry, string $file, int $priority = 0): void
    {
        throw_if(
            preg_match('#\Aresources/[A-Za-z0-9._/-]+\.css\z#', $entry) !== 1 || str_contains($entry, '..'),
            InvalidArgumentException::class,
            'A finished stylesheet stands in for a CSS entry below resources/.',
        );

        if (($this->getItem($entry)['priority'] ?? PHP_INT_MIN) <= $priority) {
            $this->setItem($entry, ['file' => $file, 'priority' => $priority]);
        }
    }

    /** @return array<string, string> entry => file, only files that are there */
    public function all(): array
    {
        $files = array_map(static fn (array $stylesheet): string => $stylesheet['file'], $this->allItems());

        return array_filter($files, is_file(...));
    }
}
