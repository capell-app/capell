<?php

declare(strict_types=1);

namespace Capell\Core\Support\PublicRead;

/** Reads what the robots setting of a page or of its translation says, in each of the forms it is stored in. */
final class RobotsDirectives
{
    /** @return list<string> */
    public static function read(mixed $stored): array
    {
        if (is_string($stored)) {
            return self::tidy(explode(',', $stored));
        }

        if (! is_array($stored)) {
            return [];
        }

        $directives = [];

        foreach ($stored as $key => $value) {
            if (is_string($key)) {
                if ($value === true) {
                    $directives[] = $key;
                }

                continue;
            }

            if (is_string($value)) {
                $directives[] = $value;
            }
        }

        return self::tidy($directives);
    }

    /** Whether one of the settings keeps the page out of search. */
    public static function keepOut(mixed ...$stored): bool
    {
        return array_any($stored, fn ($setting): bool => array_intersect(['noindex', 'none'], self::read($setting)) !== []);
    }

    /**
     * @param  array<int, string>  $directives
     * @return list<string>
     */
    private static function tidy(array $directives): array
    {
        $tidied = array_map(static fn (string $directive): string => strtolower(trim($directive)), $directives);

        return array_values(array_unique(array_filter($tidied, static fn (string $directive): bool => $directive !== '' && $directive !== '0')));
    }
}
