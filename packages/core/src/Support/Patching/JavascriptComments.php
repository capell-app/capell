<?php

declare(strict_types=1);

namespace Capell\Core\Support\Patching;

/** Tells what a JavaScript file does from what its comments say. */
final class JavascriptComments
{
    /** The source with every comment replaced by spaces, so each offset still points at the same code. */
    public static function blank(string $source): string
    {
        // Strings are matched first: a glob such as 'app/**/*.php' or an address does not start a comment. Nor does a
        // regular expression such as /\/*$/, which stands where a value can start.
        return preg_replace_callback(
            '~(["\'])(?:\\\\.|(?!\1)[^\\\\\n])*+\1|`(?:\\\\.|[^`\\\\])*+`|/\*.*?(?:\*/|\z)|//[^\n]*|[(,=:\[!&|?{;>]\s*+/(?![*/])(?:\\\\.|\[(?:\\\\.|[^\]\\\\\n])*+\]|[^/\\\\\[\n])++/~s',
            static fn (array $match): string => str_starts_with($match[0], '/')
                ? (string) preg_replace('/[^\n]/', ' ', $match[0])
                : $match[0],
            $source,
        ) ?? $source;
    }
}
