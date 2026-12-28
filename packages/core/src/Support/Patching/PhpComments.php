<?php

declare(strict_types=1);

namespace Capell\Core\Support\Patching;

use PhpToken;

/** Tells what a PHP file does from what its comments say. */
final class PhpComments
{
    /** The source with a space in place of every comment. */
    public static function strip(string $source): string
    {
        return implode('', array_map(
            static fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text,
            PhpToken::tokenize($source),
        ));
    }
}
