<?php

declare(strict_types=1);

namespace Capell\Core\Support\SlowPages;

/**
 * A statement without any value in it, so it can be kept and shown. Bound values never reach it; a value written
 * into the statement itself is replaced here. What cannot be read for certain is cut down to its first word.
 */
final class QueryShape
{
    private const int LONGEST = 1000;

    public static function of(string $sql, bool $doubleQuotesAreText = false): string
    {
        // Comments may carry an address or an account, and a text may hold what looks like a comment, so both go in one pass.
        $text = $doubleQuotesAreText ? '|"(?:[^"\\\\]|\\\\.|"")*"|\#[^\n]*' : '';
        $shape = preg_replace_callback(
            '~/\*.*?\*/|--[^\n]*|(\$[A-Za-z_0-9]*\$).*?\1|[A-Za-z]?\'(?:[^\'\\\\]|\\\\.|\'\')*\'' . $text . '~s',
            static fn (array $match): string => in_array($match[0][0], ['/', '-', '#'], true) ? ' ' : '?',
            $sql,
        );

        // What is left open was cut off or is written in a way not known here.
        if (! is_string($shape) || preg_match('~\'|/\*|\$\w*\$~', $shape) === 1 || ($doubleQuotesAreText && str_contains($shape, '"'))) {
            return self::firstWord($sql);
        }

        $shape = preg_replace(
            ['~\b0x[0-9a-f]+\b~i', '~(?<![\w"`.])-?\d+(?:\.\d+)?(?:e[+-]?\d+)?\b~i', '~\(\s*\?(?:\s*,\s*\?)+\s*\)~', '~\s+~'],
            ['?', '?', '(?)', ' '],
            $shape,
        );

        return is_string($shape) && mb_check_encoding($shape, 'UTF-8') ? mb_substr(trim($shape), 0, self::LONGEST) : self::firstWord($sql);
    }

    private static function firstWord(string $sql): string
    {
        return preg_match('/^\s*([a-z]+)\b/i', $sql, $match) === 1 ? strtolower($match[1]) . ' …' : '…';
    }
}
