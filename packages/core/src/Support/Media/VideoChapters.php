<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

/**
 * Chapters as people type them: one on each line, the time and then its name.
 */
final class VideoChapters
{
    /**
     * @return list<array{seconds: int, name: string}>
     */
    public static function parse(?string $text): array
    {
        $chapters = [];

        foreach (self::lines($text) as $line) {
            $chapter = self::chapter($line);

            if ($chapter !== null) {
                $chapters[] = $chapter;
            }
        }

        return $chapters;
    }

    /** The number of the first line that is not a time and a name, or does not come after the line before it. */
    public static function firstWrongLine(?string $text): ?int
    {
        $previous = -1;

        foreach (self::lines($text) as $number => $line) {
            $chapter = self::chapter($line);

            if ($chapter === null || $chapter['seconds'] <= $previous) {
                return $number;
            }

            $previous = $chapter['seconds'];
        }

        return null;
    }

    /** @return array<int, string> the lines with something on them, by their number */
    private static function lines(?string $text): array
    {
        $lines = [];

        foreach (preg_split('/\R/u', (string) $text) ?: [] as $index => $line) {
            if (trim($line) !== '') {
                $lines[$index + 1] = trim($line);
            }
        }

        return $lines;
    }

    /** @return array{seconds: int, name: string}|null */
    private static function chapter(string $line): ?array
    {
        if (preg_match('/^(?:(\d{1,2}):)?(\d{1,3}):([0-5]\d)\s+(?:[-–—]\s+)?(\S.*)$/u', $line, $match) !== 1) {
            return null;
        }

        // With hours in front, minutes stop at 59.
        if ($match[1] !== '' && (int) $match[2] > 59) {
            return null;
        }

        return ['seconds' => (int) $match[1] * 3600 + (int) $match[2] * 60 + (int) $match[3], 'name' => $match[4]];
    }
}
