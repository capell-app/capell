<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

/**
 * How long a video file plays, read from the few bytes at its start that say so. Knows MP4, MOV and
 * WebM; anything else, or a file that does not say, has no length.
 */
final class VideoFileLength
{
    private const int BOXES_LOOKED_AT = 200;

    private const int WEBM_BYTES_LOOKED_AT = 262_144;

    /** Whole seconds, or null when the file does not say. */
    public static function read(string $path): ?int
    {
        $file = is_file($path) ? fopen($path, 'rb') : false;

        if ($file === false) {
            return null;
        }

        try {
            $start = (string) fread($file, 12);
            $seconds = match (true) {
                substr($start, 4, 4) === 'ftyp' => self::mp4($file, (int) filesize($path)),
                str_starts_with($start, "\x1A\x45\xDF\xA3") => self::webm((string) stream_get_contents($file, self::WEBM_BYTES_LOOKED_AT, 0)),
                default => null,
            };
        } finally {
            fclose($file);
        }

        return self::wholeSeconds($seconds);
    }

    /** Anything that is not a sensible length counts as unknown, wherever it came from. */
    public static function wholeSeconds(mixed $seconds): ?int
    {
        return is_numeric($seconds) && $seconds > 0 && $seconds < 360_000 ? max(1, (int) round((float) $seconds)) : null;
    }

    /** @param resource $file */
    private static function mp4($file, int $end): ?float
    {
        $position = 0;

        // Boxes follow each other; "moov" holds the facts and starts with "mvhd", which has the length.
        for ($looked = 0; $looked < self::BOXES_LOOKED_AT && $position + 8 <= $end; $looked++) {
            fseek($file, $position);
            $header = (string) fread($file, 16);

            if (strlen($header) < 8) {
                return null;
            }

            $size = self::number($header, 0, 'N');
            $name = substr($header, 4, 4);
            $headerSize = 8;

            if ($size === 1 && strlen($header) === 16) {
                $size = self::number($header, 8, 'J');
                $headerSize = 16;
            }

            if ($name === 'mvhd') {
                fseek($file, $position + $headerSize);

                return self::movieHeader((string) fread($file, 32));
            }

            if ($name === 'moov') {
                $position += $headerSize;

                continue;
            }

            if ($size < $headerSize) {
                return null;
            }

            $position += $size;
        }

        return null;
    }

    private static function movieHeader(string $header): ?float
    {
        if (strlen($header) < 32) {
            return null;
        }

        [$scale, $length] = ord($header[0]) === 1
            ? [self::number($header, 20, 'N'), self::number($header, 24, 'J')]
            : [self::number($header, 12, 'N'), self::number($header, 16, 'N')];

        return $scale > 0 ? $length / $scale : null;
    }

    private static function webm(string $bytes): ?float
    {
        $facts = strpos($bytes, "\x15\x49\xA9\x66");

        if ($facts === false || preg_match('/\x44\x89(?:\x84(.{4})|\x88(.{8}))/s', $bytes, $length, PREG_UNMATCHED_AS_NULL, $facts) !== 1) {
            return null;
        }

        $ticks = isset($length[2]) ? unpack('E', $length[2]) : unpack('G', (string) $length[1]);
        // One tick is a thousandth of a second unless the file says otherwise.
        $nanoseconds = preg_match('/\x2A\xD7\xB1([\x81-\x84])/', $bytes, $scale, PREG_OFFSET_CAPTURE, $facts) === 1
            ? hexdec(bin2hex(substr($bytes, $scale[1][1] + 1, ord($scale[1][0]) & 0x0F)))
            : 1_000_000;

        return $ticks === false ? null : $ticks[1] * $nanoseconds / 1_000_000_000;
    }

    private static function number(string $bytes, int $offset, string $format): int
    {
        $number = unpack($format, $bytes, $offset);

        return $number === false ? 0 : (int) $number[1];
    }
}
