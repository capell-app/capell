<?php

declare(strict_types=1);

use Capell\Core\Support\Media\VideoFileLength;

function mp4Box(string $name, string $contents): string
{
    return pack('N', 8 + strlen($contents)) . $name . $contents;
}

/** The facts of a film: its clock ticks 600 times a second. */
function mp4Facts(int $seconds, bool $large = false): string
{
    $header = $large
        ? "\x01\0\0\0" . pack('JJNJ', 0, 0, 600, $seconds * 600)
        : "\0\0\0\0" . pack('NNNN', 0, 0, 600, $seconds * 600);

    return mp4Box('moov', mp4Box('mvhd', str_pad($header, 100, "\0")));
}

function lengthOf(string $bytes): ?int
{
    $path = (string) tempnam(sys_get_temp_dir(), 'film');
    file_put_contents($path, $bytes);

    try {
        return VideoFileLength::read($path);
    } finally {
        unlink($path);
    }
}

it('reads how long a film plays from its file', function (string $bytes, int $seconds): void {
    expect(lengthOf($bytes))->toBe($seconds);
})->with([
    'the facts first' => [mp4Box('ftyp', 'isom0000') . mp4Facts(72) . mp4Box('mdat', 'pictures'), 72],
    'the facts after the pictures' => [mp4Box('ftyp', 'qt  0000') . mp4Box('mdat', str_repeat('x', 5_000)) . mp4Facts(3_723), 3_723],
    'a long film' => [mp4Box('ftyp', 'isom0000') . mp4Facts(7_200, large: true), 7_200],
    'WebM' => ["\x1A\x45\xDF\xA3\x80\x15\x49\xA9\x66\x8F\x2A\xD7\xB1\x83\x0F\x42\x40\x44\x89\x88" . pack('E', 72_000.0), 72],
]);

it('has no length for a file that does not say', function (string $bytes): void {
    expect(lengthOf($bytes))->toBeNull();
})->with([
    'empty' => [''],
    'words' => ['Only words, no film at all.'],
    'cut off' => [substr(mp4Box('ftyp', 'isom0000') . mp4Facts(72), 0, 40)],
    'no facts' => [mp4Box('ftyp', 'isom0000') . mp4Box('mdat', 'pictures')],
    'a box that ends before it starts' => [mp4Box('ftyp', 'isom0000') . pack('N', 2) . 'free' . str_repeat("\0", 20)],
    'a clock that stands still' => [mp4Box('ftyp', 'isom0000') . mp4Box('moov', mp4Box('mvhd', str_repeat("\0", 100)))],
    'WebM without a length' => ["\x1A\x45\xDF\xA3\x80\x15\x49\xA9\x66\x80"],
]);
