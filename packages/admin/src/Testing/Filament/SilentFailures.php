<?php

declare(strict_types=1);

namespace Capell\Admin\Testing\Filament;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Finds the places where something can fail in front of a person without telling them why.
 *
 * AdminListSweep looks at the delete, restore and delete for good of every list. This looks at the rest: every
 * action, page and component that catches whatever goes wrong and shows a message of its own. Core and packages
 * call it from their own tests with their source folders.
 */
final class SilentFailures
{
    private const string CATCH_ALL = '/catch \(\\\\?(?:Throwable|Exception|RuntimeException|QueryException|PDOException)(?: \$\w+)?\) \{/';

    /**
     * @param  list<string>  $folders
     * @param  array<string, string>  $except  the end of a path, with why its own message is a reason already
     * @return list<string> "path:line what is wrong"
     */
    public static function in(array $folders, array $except = []): array
    {
        $found = [];

        $files = array_merge(...array_map(new Filesystem()->allFiles(...), $folders));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if (Str::endsWith($file->getPathname(), array_keys($except))) {
                continue;
            }

            foreach (self::inSource($file->getContents()) as $line => $problem) {
                $found[] = sprintf('%s:%d %s', $file->getPathname(), $line, $problem);
            }
        }

        return $found;
    }

    /** @return array<int, string> the problem by its line */
    public static function inSource(string $source): array
    {
        $found = [];

        preg_match_all('/->report(?:Complete)?BulkProcessingFailure\(\)/', $source, $uncounted, PREG_OFFSET_CAPTURE);

        foreach ($uncounted[0] as [, $offset]) {
            // The helper itself counts what it has already named.
            if (! str_contains($source, 'final class SelectionOutcome')) {
                $found[self::line($source, $offset)] = 'counts a record as failed without a reason: use SelectionOutcome::of($action)->each()';
            }
        }

        preg_match_all('/(?:Delete|Restore)Action::make\((?:(?!Action::make\()[\s\S])*?->using\((?:static )?function \([^)]*\)(?: use \([^)]*\))?(?:: void| \{)/', $source, $unanswered, PREG_OFFSET_CAPTURE);

        foreach ($unanswered[0] as [, $offset]) {
            $found[self::line($source, $offset)] = 'deletes or restores without answering true, so Filament says it failed';
        }

        preg_match_all(self::CATCH_ALL, $source, $catches, PREG_OFFSET_CAPTURE);

        foreach ($catches[0] as [$catch, $offset]) {
            $block = self::block($source, $offset + strlen($catch));

            if (Str::contains($block, ['Notification::make(', '->notify(', '->successResponse(', 'FilamentNotification::make(']) && ! str_contains($block, 'FailureReason::')) {
                $found[self::line($source, $offset)] = 'catches every error and shows a message without FailureReason::of()';
            }
        }

        ksort($found);

        return $found;
    }

    private static function block(string $source, int $start): string
    {
        $depth = 1;
        $end = $start;

        for ($length = strlen($source); $end < $length && $depth > 0; $end++) {
            $depth += match ($source[$end]) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
        }

        return substr($source, $start, $end - $start);
    }

    private static function line(string $source, int $offset): int
    {
        return substr_count($source, "\n", 0, $offset) + 1;
    }
}
