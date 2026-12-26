<?php

declare(strict_types=1);

namespace Capell\Core\Support\Locale;

use Locale;
use ResourceBundle;

/** The locale a language code most likely stands for: de_DE for de. */
final class UsualLocale
{
    /** Null where more than one country is as likely, such as sv for Sweden and Finland. */
    public static function of(string $code): ?string
    {
        $code = (string) Locale::canonicalize(trim($code));

        if ($code === 'en') {
            return 'en_GB';
        }

        if (preg_match('/\A[a-z]{2,3}_[A-Z]{2}\z/', $code) === 1) {
            return $code;
        }

        $known = array_values(preg_grep('/\A' . preg_quote($code, '/') . '_[A-Z]{2}\z/', ResourceBundle::getLocales('') ?: []) ?: []);
        $own = $code . '_' . strtoupper($code);

        return in_array($own, $known, true) ? $own : (count($known) === 1 ? $known[0] : null);
    }
}
