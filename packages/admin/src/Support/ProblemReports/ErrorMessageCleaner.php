<?php

declare(strict_types=1);

namespace Capell\Admin\Support\ProblemReports;

/**
 * An error message mixes PHP's own words with whatever the site was working on: a title, a name, a row of a
 * table. Nothing marks where one ends, so this keeps what is known to be technical and replaces all the rest.
 * The file and line beside the message say exactly which message it was.
 */
final class ErrorMessageCleaner
{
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

    /** @var list<string>|null */
    private ?array $technicalWords = null;

    public function clean(string $message): string
    {
        $message = mb_substr(mb_convert_encoding($message, 'UTF-8', 'UTF-8'), 0, 2000);

        // From here on a database message repeats the statement with the values in it.
        $message = preg_split('~\s\((?:Connection|SQL|Host|Database)\s?:|[\r\n]|\s\{"~i', $message)[0] ?? '';

        $message = $this->withoutQuotedText($message);

        $isDatabaseError = str_starts_with($message, 'SQLSTATE[');
        $words = [];

        foreach (preg_split('~\s+~u', trim($message)) ?: [] as $word) {
            if ($isDatabaseError && preg_match('~^\d{1,4}$~', $word) === 1) {
                // Only the first number is the database's error code; later ones can be values.
                $isDatabaseError = false;
                $words[] = $word;

                continue;
            }

            $words[] = $this->isTechnical($word) ? $word : ReportTextCleaner::REMOVED;
        }

        return trim((string) preg_replace('~(?:' . preg_quote(ReportTextCleaner::REMOVED, '~') . '\s*){2,}~u', ReportTextCleaner::REMOVED . ' ', implode(' ', $words)));
    }

    /** Takes out everything from the first opening quote to the last closing one, as a value can hold quotes itself. */
    private function withoutQuotedText(string $message): string
    {
        $message = (string) preg_replace('~[' . self::QUOTES . '](' . PublicCode::namespacePattern() . ')[' . self::QUOTES . ']~u', '$1', $message);
        $opening = '(?<![\p{L}\p{N}])[' . self::QUOTES . ']';

        return (string) preg_replace([
            '~' . $opening . '.*[' . self::QUOTES . '](?![\p{L}\p{N}])~u',
            // Cut off in the middle of a value: there is no closing quote to wait for.
            '~' . $opening . '.*$~u',
        ], ReportTextCleaner::REMOVED, $message);
    }

    private function isTechnical(string $word): bool
    {
        if ($word === ReportTextCleaner::REMOVED) {
            return true;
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

    /** @return list<string> */
    private function technicalWords(): array
    {
        return $this->technicalWords ??= preg_split('~\s+~', trim(self::TECHNICAL_WORDS)) ?: [];
    }
}
