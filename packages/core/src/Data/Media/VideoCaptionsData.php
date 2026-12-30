<?php

declare(strict_types=1);

namespace Capell\Core\Data\Media;

use Capell\Core\Support\Media\CaptionsFile;

/** Captions that were read line by line and written out again as WebVTT; see {@see CaptionsFile}. */
final readonly class VideoCaptionsData
{
    public function __construct(
        /** The name of the file somebody uploaded. */
        public string $name,
        public string $vtt,
        public int $lines,
    ) {}

    public static function fromStored(mixed $stored): ?self
    {
        $vtt = data_get($stored, 'vtt');

        if (! is_string($vtt) || ! str_starts_with($vtt, 'WEBVTT')) {
            return null;
        }

        $name = data_get($stored, 'name');

        return new self(is_string($name) ? $name : '', $vtt, (int) data_get($stored, 'lines', 0));
    }

    /** Names these exact captions, so an address with it can be kept by a browser for good. */
    public function version(): string
    {
        return substr(hash('sha256', $this->vtt), 0, 16);
    }

    /** @return array{name: string, vtt: string, lines: int} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'vtt' => $this->vtt, 'lines' => $this->lines];
    }
}
