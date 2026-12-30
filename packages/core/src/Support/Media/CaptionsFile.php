<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Data\Media\VideoCaptionsData;
use Capell\Core\Exceptions\CaptionsFileRefusedException;

/**
 * Reads a captions file (.vtt or .srt) and writes it out again.
 *
 * Nothing of the upload is kept but the times and the words. Styles, regions and
 * comments of a WebVTT file go, the marks browsers know for italics, bold and
 * underlining go too, and any other markup is a reason to refuse the file.
 */
final class CaptionsFile
{
    public const int MaximumBytes = 1024 * 1024;

    private const string TIME = '(?:(\d{1,3}):)?([0-5]?\d):([0-5]\d)[.,](\d{3})';

    /** Marks that caption editors write and that carry no address, script or style. Runs of spaces are read once, so a long line stays quick. */
    private const string PLAIN_MARK = '~</?(?:i|b|u|ruby|rt|c(?:\.[\w.-]+)?|v(?:\.[\w.-]+)?(?:\s++[^<>"\'=]*+)?|lang(?:\s+[A-Za-z0-9-]+)?|font(?:\s+color\s*=\s*"?#?\w+"?)?)\s*+>|<\d{1,3}(?::\d{2}){1,2}\.\d{3}>|\{\\\\an?\d{1,2}\}~i';

    /**
     * @throws CaptionsFileRefusedException
     */
    public static function read(string $name, string $contents): VideoCaptionsData
    {
        throw_if(strlen($contents) > self::MaximumBytes, CaptionsFileRefusedException::tooLarge());

        $lines = preg_split('/\r\n|\r|\n/', self::asUtf8($contents)) ?: [];
        $cues = [];
        $count = count($lines);

        for ($index = 0; $index < $count; $index++) {
            if (preg_match('/^\s*' . self::TIME . '\s*-->\s*' . self::TIME . '(?:\s.*)?$/', $lines[$index], $time) !== 1) {
                continue;
            }

            $start = self::milliseconds($time[1], $time[2], $time[3], $time[4]);
            $end = self::milliseconds($time[5], $time[6], $time[7], $time[8]);
            $words = [];

            while ($index + 1 < $count && trim($lines[$index + 1]) !== '' && ! str_contains($lines[$index + 1], '-->')) {
                $index++;
                $words[] = self::plainWords($lines[$index], $index + 1);
            }

            $words = array_values(array_filter($words, static fn (string $line): bool => $line !== ''));

            if ($words !== [] && $end > $start) {
                $cues[] = [$start, $end, $words];
            }
        }

        throw_if($cues === [], CaptionsFileRefusedException::unreadable());

        // Markup outside the captions is thrown away with the rest, but a file that carries a script is not a captions file.
        foreach ($lines as $index => $line) {
            throw_if(preg_match('~<\s*+/?\s*+(?:script|iframe|object|embed|svg|html|img|link|meta|style)\b~i', $line) === 1, CaptionsFileRefusedException::unsafe($index + 1));
        }

        return new VideoCaptionsData(
            name: mb_substr(basename(str_replace('\\', '/', $name)), 0, 255),
            vtt: self::write($cues),
            lines: count($cues),
        );
    }

    /** What the captions say, as sentences to read: a starting point for the full text. */
    public static function transcript(VideoCaptionsData $captions): string
    {
        $words = [];

        foreach (explode("\n\n", $captions->vtt) as $block) {
            $lines = explode("\n", trim($block));

            if (str_contains($lines[0], '-->')) {
                $words[] = html_entity_decode(implode(' ', array_slice($lines, 1)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return implode(' ', $words);
    }

    private static function plainWords(string $line, int $number): string
    {
        $words = (string) preg_replace(self::PLAIN_MARK, '', $line);

        throw_if(preg_match('~<\s*[/!?a-z]~i', $words) === 1, CaptionsFileRefusedException::unsafe($number));

        // Written entities such as &amp; mean the sign itself; every sign is written as an entity again below.
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($words, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @param list<array{int, int, list<string>}> $cues */
    private static function write(array $cues): string
    {
        usort($cues, static fn (array $first, array $second): int => $first[0] <=> $second[0]);

        $blocks = array_map(static fn (array $cue): string => self::time($cue[0]) . ' --> ' . self::time($cue[1]) . "\n"
            . implode("\n", array_map(static fn (string $line): string => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $line), $cue[2])), $cues);

        return "WEBVTT\n\n" . implode("\n\n", $blocks) . "\n";
    }

    private static function milliseconds(string $hours, string $minutes, string $seconds, string $thousandths): int
    {
        return (((int) $hours * 60 + (int) $minutes) * 60 + (int) $seconds) * 1000 + (int) $thousandths;
    }

    private static function time(int $milliseconds): string
    {
        $seconds = intdiv($milliseconds, 1000);

        return sprintf('%02d:%02d:%02d.%03d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60, $milliseconds % 1000);
    }

    private static function asUtf8(string $contents): string
    {
        $encoding = match (true) {
            str_starts_with($contents, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($contents, "\xFE\xFF") => 'UTF-16BE',
            // Older caption editors on Windows save in its own Western encoding.
            ! mb_check_encoding($contents, 'UTF-8') => 'Windows-1252',
            default => 'UTF-8',
        };

        $text = (string) preg_replace('/^\x{FEFF}/u', '', mb_convert_encoding($contents, 'UTF-8', $encoding));

        // A file with control characters is not text.
        throw_if(preg_match('/[\x00-\x08\x0B\x0E-\x1F]/', $text) === 1, CaptionsFileRefusedException::unreadable());

        return $text;
    }
}
