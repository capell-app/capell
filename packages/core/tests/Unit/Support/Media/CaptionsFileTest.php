<?php

declare(strict_types=1);

use Capell\Core\Data\Media\VideoCaptionsData;
use Capell\Core\Exceptions\CaptionsFileRefusedException;
use Capell\Core\Support\Media\CaptionsFile;

const SPOKEN_VTT = "WEBVTT\n\n00:01.000 --> 00:03.000\nWe start the dough at four.\n\n00:00:03.000 --> 00:00:05.500\nIt rests & rises.\n";

it('keeps the times and words of a captions file', function (string $name, string $contents): void {
    $captions = CaptionsFile::read($name, $contents);

    expect($captions->lines)->toBe(2)
        ->and($captions->name)->toBe($name)
        ->and($captions->vtt)->toStartWith('WEBVTT')
        ->toContain('00:00:01.000 --> 00:00:03.000')
        ->and(CaptionsFile::transcript($captions))->toBe('We start the dough at four. It rests & rises.');
})->with([
    'WebVTT' => ['bread.vtt', SPOKEN_VTT],
    'SubRip' => ['bread.srt', "1\r\n00:00:01,000 --> 00:00:03,000\r\nWe start the dough at four.\r\n\r\n2\r\n00:00:03,000 --> 00:00:05,500\r\n<i>It rests</i> &amp; <font color=\"#fff\">rises</font>.\r\n"],
    'UTF-16' => ['bread.vtt', "\xFF\xFE" . mb_convert_encoding(SPOKEN_VTT, 'UTF-16LE', 'UTF-8')],
    'with speakers, styles and notes' => ['bread.vtt', "WEBVTT\n\nSTYLE\n::cue { background: url(https://tracker.example/x) }\n\nNOTE to the editor\n\n00:01.000 --> 00:03.000 align:start\n<v Agnes>We start the dough at four.</v>\n\n00:03.000 --> 00:05.500\nIt rests & rises.\n"],
]);

it('keeps the letters of an older Windows file', function (): void {
    $captions = CaptionsFile::read('brot.srt', mb_convert_encoding("1\n00:00:01,000 --> 00:00:03,000\nFrisches Brot für alle\n", 'Windows-1252', 'UTF-8'));

    expect(CaptionsFile::transcript($captions))->toBe('Frisches Brot für alle');
});

it('takes no style, address or comment over from the file', function (): void {
    $captions = CaptionsFile::read('bread.vtt', "WEBVTT\n\nSTYLE\n::cue { background: url(https://tracker.example/x) }\n\nNOTE secret remark\n\n00:01.000 --> 00:03.000 position:10%\nBread\n");

    expect($captions->vtt)->not->toContain('tracker.example')->not->toContain('remark')->not->toContain('STYLE');
});

it('refuses a captions file with code in it', function (string $contents): void {
    expect(fn (): VideoCaptionsData => CaptionsFile::read('bread.vtt', $contents))->toThrow(CaptionsFileRefusedException::class);
})->with([
    'a script in a line' => ["WEBVTT\n\n00:01.000 --> 00:03.000\n<script>alert(1)</script>\n"],
    'a picture that runs code' => ["WEBVTT\n\n00:01.000 --> 00:03.000\nBread <img src=x onerror=alert(1)>\n"],
    'a link' => ["WEBVTT\n\n00:01.000 --> 00:03.000\n<a href=\"https://example.com\">Bread</a>\n"],
    'code hidden in a known mark' => ["WEBVTT\n\n00:01.000 --> 00:03.000\n<v onclick=\"alert(1)\">Bread</v>\n"],
    'a mark in two halves' => ["WEBVTT\n\n00:01.000 --> 00:03.000\n<scr<i>ipt>alert(1)</scr</i>ipt>\n"],
    'a script before the captions' => ["<script>alert(1)</script>\n\n00:01.000 --> 00:03.000\nBread\n"],
    'a web page' => ['<!doctype html><html><body>Bread</body></html>'],
    'no captions' => ["WEBVTT\n\nBread\n"],
    'not text' => ["WEBVTT\n\n00:01.000 --> 00:03.000\nBread\0\n"],
    'too much' => ["WEBVTT\n\n00:01.000 --> 00:03.000\n" . str_repeat('Bread ', 300_000)],
]);

it('answers soon for a line made of spaces', function (): void {
    $started = hrtime(true);

    try {
        CaptionsFile::read('bread.vtt', "WEBVTT\n\n00:01.000 --> 00:03.000\nBread\n<" . str_repeat(' ', 200_000) . "\n");
    } catch (CaptionsFileRefusedException) {
        // Refusing the file is as good as reading it; keeping somebody waiting is not.
    }

    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
});

it('refuses a line it cannot read rather than leaving it out', function (): void {
    expect(fn (): VideoCaptionsData => CaptionsFile::read('bread.vtt', "WEBVTT\n\n00:01.000 --> 00:03.000\n<v " . str_repeat(' ', 2_000) . "Bread\n\n00:03.000 --> 00:04.000\nRolls\n"))
        ->toThrow(CaptionsFileRefusedException::class);
});

it('shows signs that look like code as the signs they are', function (): void {
    $captions = CaptionsFile::read('code.vtt', "WEBVTT\n\n00:01.000 --> 00:03.000\nWrite &lt;script&gt; here, 2 < 3\n");

    expect($captions->vtt)->toContain('&lt;script&gt;')->not->toContain('<script')
        ->and(CaptionsFile::transcript($captions))->toBe('Write <script> here, 2 < 3');
});
