<?php

declare(strict_types=1);

namespace Capell\Admin\Support\ProblemReports;

/**
 * Takes out of a person's own sentences what should not stand on a public page: addresses, keys, mail
 * addresses, numbers to call, places on the server, and the words they are told belong to the site.
 * It keeps the sentence around them; the person reads the result and has the last word.
 */
final class ReportTextCleaner
{
    /** The same mark in every language, so the report reads the same for whoever opens it. */
    public const string REMOVED = '[…]';

    /** What a password or key is called, in both languages. */
    private const string SECRET = '(?:[\w-]*(?:passwords?|passw[oö]rt(?:er)?|passwd|kennw[oö]rt(?:er)?|secrets?|tokens?|credentials?)|passcodes?|passphrase|zugangsdaten|geheimnis|(?:api|app|access|private|licen[cs]e|activation)[ _-]?keys?|[\w-]*schlüssel|lizenz(?:nummer|code)?|pass|pwd|pw|pin)';

    /** "for the admin account", "für den Shop", "for jane@example.com". */
    private const string WHOSE = '(?:\s+(?:for|of|to|on|für|von|vom|zum|zur|auf|bei|des|der)(?:\s+(?!(?:and|und)\b)[^\s:=.!?]+(?:\.[^\s:=.!?]+)*){1,4}?)?';

    /** "Password (new):". */
    private const string NOTE = '(?:\s*\([^()\r\n]{1,40}\))?';

    private const string SAYS = '(?:is|are|was|were|ist|sind|war|waren|lautete?n?|heißt|heisst|hieß)\b';

    private const string QUOTED = '(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|`[^`\r\n]*`|[„“”][^“”\r\n]*[“”]|[‚‘][^‘’\r\n]*[‘’]|[«»‹›][^«»‹›\r\n]*[«»‹›])';

    /** One word with a digit or a sign in it, as an ordinary word has neither. */
    private const string UNUSUAL_WORD = '(?=\S*(?:\d|[#$%&*+=@^§€]|!\S))[^\s()]{4,}';

    /** What a report says about a password without naming it: "is not accepted", "ist falsch". */
    private const string STATE = '(?:(?:not|never|always|still|now|too|nicht|nie|immer|noch|jetzt|zu)\s+){0,2}(?:accepted|refused|rejected|wrong|incorrect|correct|right|invalid|valid|empty|missing|gone|expired|saved|shown|set|required|short|long|weak|falsch|richtig|korrekt|ungültig|gültig|leer|weg|abgelaufen|gespeichert|angezeigt|angenommen|akzeptiert|abgelehnt|gesetzt|kurz|lang|schwach)(?=\s*(?:[.,;!?)]|\R|\z)|\s+(?:and|but|or|und|aber|oder)\s)';

    /** An exclamation mark can belong to a password, so it does not end the sentence. */
    private const string SENTENCE_CHARACTER = '(?!\s(?:and|und|but|aber)\s|[.?;](?:\s|\z))[^\r\n]';

    private const string SENTENCE = '(?:' . self::SENTENCE_CHARACTER . ')+';

    /** Where a pasted database error or statement begins. */
    private const string DATABASE = '(?:SQLSTATE\[|\bduplicate (?:entry\s+["\'‘“]|key value\b)|\bDETAIL:|\((?:Connection|SQL|Host|Database)\s?:|\bSQL:|\binsert\s+into\s+\S+\s*(?:\(|values\b)|\b(?:from|into|update)\s+`\w|\b(?:from|into|update)\s+["\[][\w."\[\]]+\s+(?:where\s+\S+\s*(?:[=<>]|like\b|in\s*\()|set\s+\S+\s*=|values\b|(?:inner|left|right)\s+join\b|(?:order|group)\s+by\b|limit\s+\d)|\bupdate\s+\S+\s+set\s+\S+\s*=|\bselect\s+\*|\b(?:select\s[^\r\n]*?|delete\s+)from\s+\S+\s+where\s+\S+\s*(?:[=<>]|like\b|in\s*\())';

    /** @var list<string> */
    private const array PATTERNS = [
        '~-----BEGIN [^-]+-----.*?(?:-----END [^-]+-----|\z)~su',
        // A setting of the server, such as DB_USERNAME=…, and a session or cookie.
        '~\b([A-Z][A-Z\d]*(?:_[A-Z\d]+)+\s*=\s*)[^\r\n]+~u',
        '~\b([\w-]*(?:session|cookie)[\w-]*\s*[:=]+\s*)[^\r\n]+~iu',
        // What stands after "Password:", "Passwort für den Shop =" or "Login:", to the end of the sentence.
        '~\b((?:' . self::SECRET . self::WHOSE . self::NOTE . '|(?:user|benutzer|nutzer|anmelde|login)[ _-]?(?:name)?|login)["\']?\s*(?:' . self::SAYS . '\s*)?(?:[:=]+>?|→|[–—-]+>?(?=\s))\s*)(?:' . self::QUOTED . '|' . self::SENTENCE . ')~iu',
        // "My password is now …", "Das Kennwort für den Shop lautet …", to the end of the clause.
        '~\b(' . self::SECRET . self::WHOSE . self::NOTE . '\s+' . self::SAYS . '\s++)(?!' . self::STATE . ')(?:' . self::QUOTED . '|(?:(?!,\s)' . self::SENTENCE_CHARACTER . ')+)~iu',
        // Straight after the word: "password hunter2", "Passwort „Sommer 2026“".
        '~\b(' . self::SECRET . self::WHOSE . '\s+\(?)(?:' . self::QUOTED . '|' . self::UNUSUAL_WORD . ')~iu',
        // "I changed my password to …", "Ich habe das Passwort auf … geändert".
        '~\b(' . self::SECRET . self::WHOSE . '\s+(?:from|to|von|auf|in|zu)\s+)(?:' . self::QUOTED . '|' . self::UNUSUAL_WORD . ')~iu',
        // "define('DB_PASSWORD', '…')".
        '~\b(' . self::SECRET . '["\']\s*,\s*)' . self::QUOTED . '~iu',
        // The second of two: "password hunter2 or hunter3", "from … to …".
        '~\b(' . self::SECRET . '\b[^\r\n]{0,60}?\[…\],?\s+(?:and|or|to|und|oder|auf|zu|in)\s+)(?:' . self::QUOTED . '|' . self::UNUSUAL_WORD . ')~iu',
        // A line of a stack trace can hold the values a function was called with.
        '~^\s*#\d+\s[^\r\n]*(?:\(\d+\):|->|::)[^\r\n]*~mu',
        '~\b[A-Z\d]{4,}(?:-[A-Z\d]{4,}){2,}\b~u',
        '~\b(?:Bearer|Basic)\s+[\w.+/=-]{8,}~iu',
        '~\b[a-z][a-z0-9+.-]*://[^\s<>"]+~iu',
        '~[^\s<>"\'(),;:„“]+@[^\s<>"\'(),;:„“]+~u',
        // A handle names a person, and GitHub would tell them.
        '~(?<![\p{L}\p{N}])@[\w-]+~u',
        // Places on a server: Windows and network paths may hold spaces, so they run to the end of the line.
        '~(?<!\w)(?:[A-Za-z]:\\\\|\\\\\\\\)[^\r\n"<>|]*~u',
        '~(?<![\p{L}\p{N}])[\p{L}\p{N}._\~-]*/(?:[^\s/"\']+/)+[^\s"\',;]*~u',
        '~(?<![\p{L}\p{N}])\~?/[\p{L}\p{N}._-]+[^\s"\',;]*~u',
        // Web addresses without a scheme, which also covers file names.
        '~(?<![\p{L}\p{N}])(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?\.)+\p{L}{2,}(?::\d+)?(?:/[^\s"\',;]*)?~u',
        '~\blocalhost(?::\d+)?\b~iu',
        '~(?<![\w:])(?:[a-f0-9]{0,4}:){2,7}[a-f0-9]{0,4}(?![\w:])~iu',
        '~\b(?:\d{1,3}\.){3}\d{1,3}\b~u',
        // Long keys and ids, with a digit in them so that a long German word stays.
        '~(?<![\p{L}\p{N}])(?=[\w+/=-]*\d)(?=[\w+/=-]*[A-Za-z])[\w+/=-]{16,}~u',
        '~\b(?:sk|pk|rk|whsec|ghp|gho|ghs|ghu|github_pat|xox[a-z]|AKIA|CAPELL)[_-]?[A-Za-z0-9_-]{8,}~u',
        '~(?<![\p{L}\p{N}])(?:\+|00?)?\(?\d[\d ()/-]{6,}\d(?!\p{N})~u',
        // Streets and towns, written the German and the English way.
        '~\b\p{Lu}[\p{L}-]*(?:straße|strasse|str\.|weg|platz|allee|gasse|ring|damm|ufer)\s*\d+\s?[a-z]?\b~u',
        '~\b(?:\p{Lu}[\p{L}-]*\s)+(?:Straße|Strasse|Str\.|Weg|Platz|Allee|Gasse|Ring|Damm|Ufer)\s*\d+\s?[a-z]?\b~u',
        '~\b\d{5}\s+\p{Lu}[\p{L}-]+~u',
        '~\b\d+[a-z]?\s+(?:\p{Lu}[\p{L}\'’-]*\s+){1,3}(?:Street|St|Road|Rd|Avenue|Ave|Lane|Ln|Drive|Dr|Close|Way|Square|Court|Place|Terrace|Gardens|Crescent|Hill)\b~u',
        '~\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b~u',
    ];

    /** @param  list<string>  $siteWords  Titles and names this installation holds. */
    public function clean(string $text, array $siteWords = []): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');

        // It holds the statement with the values in it, up to its last bracket. Only known technical words stay.
        $text = preg_replace_callback(
            '~' . self::DATABASE . '(?:(?:(?!\R\s*\R).)*\))?[^\r\n]*~sui',
            static fn (array $match): string => new ErrorMessageCleaner()->clean($match[0]),
            $text,
        ) ?? self::REMOVED;

        foreach (self::PATTERNS as $pattern) {
            // A pattern that fails must not let the text through as it was.
            $text = preg_replace_callback(
                $pattern,
                static fn (array $match): string => ($match[1] ?? '') . self::REMOVED,
                $text,
            ) ?? self::REMOVED;
        }

        usort($siteWords, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($siteWords as $word) {
            if (trim($word) === '') {
                continue;
            }

            $text = preg_replace('~(?<![\p{L}\p{N}])' . preg_quote(trim($word), '~') . '(?![\p{L}\p{N}])~iu', self::REMOVED, $text) ?? self::REMOVED;
        }

        return trim($text);
    }
}
