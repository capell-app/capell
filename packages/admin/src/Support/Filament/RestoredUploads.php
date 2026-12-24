<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Filament;

use Filament\Forms\Components\BaseFileUpload;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

/**
 * Rebuilding the blocks of a recovered form loads their files from the record again, which
 * undoes what the recovery added, removed or put in another order. This puts the recovered
 * files back.
 */
final class RestoredUploads
{
    /**
     * A box the recovery does not know, such as one in stored blocks, keeps the files of the record:
     * an empty box would delete them on the next save.
     *
     * @param  mixed  $recovered  the content's state before it was rebuilt, whose items had other keys
     */
    public static function putBack(Component $content, mixed $recovered): void
    {
        $prefix = $content->getStatePath() . '.';

        foreach (self::uploadsIn($content) as $upload) {
            $files = self::recoveredState(explode('.', Str::after((string) $upload->getStatePath(), $prefix)), $content->getRawState(), $recovered);

            if (is_array($files) && array_all(array_keys($files), static fn (int|string $key): bool => Str::isUuid($key))) {
                $upload->rawState($files);
            }
        }
    }

    /** @return iterable<BaseFileUpload> */
    public static function uploadsIn(Component|Schema|null $parent): iterable
    {
        $schemas = $parent instanceof Component ? $parent->getChildSchemas(withHidden: true) : array_filter([$parent]);

        foreach ($schemas as $schema) {
            foreach ($schema->getComponents(withActions: false, withHidden: true) as $child) {
                if ($child instanceof BaseFileUpload) {
                    yield $child;
                } elseif ($child instanceof Component) {
                    yield from self::uploadsIn($child);
                }
            }
        }
    }

    /**
     * Follows a path of the rebuilt content through the recovered one. Items are given new keys but keep their order.
     *
     * @param  list<string>  $path
     */
    private static function recoveredState(array $path, mixed $rebuilt, mixed $recovered): mixed
    {
        foreach ($path as $segment) {
            if (! is_array($rebuilt) || ! is_array($recovered)) {
                return null;
            }

            $position = array_search($segment, array_map(strval(...), array_keys($rebuilt)), true);
            $key = Str::isUuid($segment) && $position !== false ? (array_keys($recovered)[$position] ?? null) : $segment;
            $rebuilt = $rebuilt[$segment] ?? null;
            $recovered = $key === null ? null : ($recovered[$key] ?? null);
        }

        return $recovered;
    }
}
