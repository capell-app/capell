<?php

declare(strict_types=1);

namespace Capell\Core\Support\ProblemReports;

/**
 * An error message mixes PHP's own words with whatever the site was working on: a title, a name, a row of a
 * table. Nothing marks where one ends, so this keeps what is known to be technical and replaces all the rest.
 * The file and line beside the message say exactly which message it was.
 */
final class ErrorMessageCleaner
{
    /** The same mark in every language, so the report reads the same for whoever opens it. */
    public const string REMOVED = '[…]';

    /** Words of PHP, Laravel and database messages. Never add a word a page, person or company could be called. */
    private const string TECHNICAL_WORDS = <<<'WORDS'
        a abstract access accessed actually allocate allocated allowed already an and any are argument arguments array as
        at attempt attempted attribute be been before being binding bool boolean by bytes cache call called callable can
        cannot can't cascade changed check class clause closed column command component configured connect connection
        constant constraint contain contains convert could couldn't create data database date deadlock declared default
        defined denied deprecated directory disk division does doesn't driver duplicate either empty enough entry enum
        error even exactly exceeded exception execute executed execution exhausted exist exists expected expects failed
        fails fatal field fields file float for foreign found from function general given got had handler has have header
        headers host id in incorrect index infinite initialization initialized input instance instantiate insufficient int
        integer integrity interface into invalid is it iterable json key keys left length limit line list load loaded
        local lock locked long loop lost many match maximum may member memory method methods middleware mismatch missing mixed
        model modify more must named near new no non-null non-object not null nullable number numeric object of offset on
        only open operand operands or out parameter parent parse passed permission php port private process
        property protected public queries query queue read readable readonly recursion redeclare refused registered
        relationship required resolvable resolve resolved resource result results return returned returns right route
        row rows run running schema seconds sent server set should size sqlstate stack statement static step stream string
        such supported syntax table temporary than the there this time timed timeout to token too traversable tried truncated trying
        try type types unable undefined unexpected uninitialized unique unknown unresolvable unserialize unsupported use
        used using valid value values variable version view violation violated was were when while with within without
        write writable wrong zero
        WORDS;

    private const string QUOTES = '"\'`„“”‚‘’«»‹›';

    /** What stands after "password:", "user =" or "[token] =>" is never kept, not even when it is made of technical words. */
    private const string NAMES_A_PRIVATE_VALUE = '~((?:passwor[dt]|passphrase|passwd|kennwort|pwd|secret|token|key|credentials|user|username|login|e?mail|host|port|database|authorization)[' . self::QUOTES . '\])]*\s*(?!::)[:=：]+>?).*$~isu';

    /** The code of the database itself: "[1045]" right after the state, or the number after the first words. */
    private const string DATABASE_CODE = '~^SQLSTATE\[\w{5}\](?::?\s+\[\d{1,4}\]|:[^:\d]*:\s+\d{1,4})(?![^\s:])~u';

    private const string VERSION = '~^[\^\~<>=v]{0,3}\d{1,3}(?:\.(?:\d{1,4}|\*)){0,2}$~';

    /** @var list<string>|null */
    private ?array $technicalWords = null;

    /** @param list<string> $moreWords Words that are technical where this message comes from. */
    public function __construct(private readonly array $moreWords = []) {}

    public function clean(string $message): string
    {
        $message = mb_substr(mb_convert_encoding($message, 'UTF-8', 'UTF-8'), 0, 2000);

        // From here on a database message repeats the statement with the values in it.
        $message = preg_split('~\s\((?:Connection|SQL|Host|Database)\s?:|[\r\n]|\s\{"~i', $message)[0] ?? '';

        // PostgreSQL repeats the whole row in brackets.
        $message = (string) preg_replace('~(\brow contains )\(.*$~isu', '$1' . self::REMOVED, $message);

        $message = (string) preg_replace(self::NAMES_A_PRIVATE_VALUE, '$1 ' . self::REMOVED, $message);
        $message = $this->withoutTextInBrackets($this->withoutQuotedText($message));

        // Every other number can be a value.
        $databaseCode = preg_match(self::DATABASE_CODE, $message, $match) === 1 ? count(preg_split('~\s+~u', $match[0]) ?: []) - 1 : null;
        $words = [];
        $last = '';
        $beforeLast = '';

        foreach (preg_split('~\s+~u', trim($message)) ?: [] as $position => $word) {
            $isKept = $position === $databaseCode || $this->isTechnical($word) || $this->isKnownNumber($word, $last, $beforeLast);
            $words[] = $isKept ? $word : self::REMOVED;
            $beforeLast = $last;
            $last = trim($word, '()[],.:;');
        }

        return trim((string) preg_replace('~(?:' . preg_quote(self::REMOVED, '~') . '\s*){2,}~u', self::REMOVED . ' ', implode(' ', $words)));
    }

    /** Whether a value that begins on this line may go on in the next one: after a label, an open quote or an open bracket. */
    public function valueMayGoOn(string $line): bool
    {
        return preg_match(self::NAMES_A_PRIVATE_VALUE, $line) === 1
            || preg_match('~(?<![\p{L}\p{N}])[' . self::QUOTES . '](?!.*[' . self::QUOTES . '](?![\p{L}\p{N}]))~u', $line) === 1
            || preg_match_all('~(?<![\p{L}\p{N}])[' . self::QUOTES . ']|[' . self::QUOTES . '](?![\p{L}\p{N}])~u', $line) % 2 === 1
            || mb_substr_count($line, '[') > mb_substr_count($line, ']');
    }

    /** A value can stand in brackets instead of quotes: "at [value]", or several words between the two brackets. */
    private function withoutTextInBrackets(string $message): string
    {
        $inside = '(?:' . preg_quote(self::REMOVED, '~') . '|[^\[\]])*';

        return (string) preg_replace([
            '~(?<=\bat )\[(?:.*\]|.*$)~iu',
            '~\[' . $inside . '\s' . $inside . '(?:\]|$)~u',
        ], self::REMOVED, $message);
    }

    /** Takes out everything from the first opening quote to the last closing one, as a value can hold quotes itself. */
    private function withoutQuotedText(string $message): string
    {
        $message = (string) preg_replace('~[' . self::QUOTES . '](' . PublicCode::namespacePattern() . ')[' . self::QUOTES . ']~u', '$1', $message);
        $message = (string) preg_replace_callback(
            '~[' . self::QUOTES . ']([a-z0-9-]+/[a-z0-9._-]+)[' . self::QUOTES . ']~u',
            static fn (array $match): string => PublicCode::isPackage($match[1]) ? $match[1] : $match[0],
            $message,
        );
        $opening = '(?<![\p{L}\p{N}])[' . self::QUOTES . ']';

        return (string) preg_replace([
            '~' . $opening . '.*[' . self::QUOTES . '](?![\p{L}\p{N}])~u',
            // Cut off in the middle of a value: there is no closing quote to wait for.
            '~' . $opening . '.*$~u',
        ], self::REMOVED, $message);
    }

    private function isTechnical(string $word): bool
    {
        if ($word === self::REMOVED || in_array($word, $this->moreWords, true)) {
            return true;
        }

        if (preg_match('~^\[?([^\[\]]+)(?:\[([^\[\]]+)\])?[\],.:;]*$~', $word, $package) === 1 && PublicCode::isPackage($package[1])) {
            return ! isset($package[2]) || preg_match(self::VERSION, $package[2]) === 1;
        }

        $word = trim($word, '()[]{}<>.,:;!?');

        if (preg_match('~^SQLSTATE\[\w{5}$~', $word) === 1) {
            return true;
        }

        if (preg_match('~^(' . PublicCode::namespacePattern() . ')(?:(?:::|->)\$?\w+)?$~', $word) === 1) {
            return true;
        }

        return in_array(mb_strtolower($word), $this->technicalWords(), true);
    }

    /** The version of a package everybody can know, or a number that says which error it was. */
    private function isKnownNumber(string $word, string $last, string $beforeLast): bool
    {
        $word = trim($word, '()[],.:;');
        $last = mb_strtolower($last);

        if (preg_match('~^\d{1,3}$~', $word) === 1) {
            return $last === 'http' || in_array(mb_strtolower($beforeLast) . ' ' . $last, ['exit code', 'curl error'], true);
        }

        return preg_match(self::VERSION, $word) === 1
            && (in_array($last, ['php', 'version'], true) || str_starts_with($last, 'ext-') || PublicCode::isPackage($last));
    }

    /** @return list<string> */
    private function technicalWords(): array
    {
        return $this->technicalWords ??= [...preg_split('~\s+~', trim(self::TECHNICAL_WORDS)) ?: [], ...$this->moreWords];
    }
}
