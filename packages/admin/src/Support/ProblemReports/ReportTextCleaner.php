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

    /** @var list<string> */
    private const array PATTERNS = [
        '~-----BEGIN [^-]+-----.*?(?:-----END [^-]+-----|\z)~su',
        // A key or password that is named: "password is …", "Passwort: …", "API_KEY=…". Both languages.
        '~\b((?:[\w-]*(?:password|passwort|passwd|kennwort|secret|token|credential)|zugangsdaten|geheimnis|(?:api|app|access|private|licen[cs]e|activation)[ _-]?key|[\w-]*schlüssel|lizenz(?:nummer|code)?|pwd|pin)["\']?\s*(?:[:=]+|\bis\b|\bwas\b|\bist\b|\bwar\b|\blautet\b)\s*)(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|„[^“\r\n]*“|\S+)~iu',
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
