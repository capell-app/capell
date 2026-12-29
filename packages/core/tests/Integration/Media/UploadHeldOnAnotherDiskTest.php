<?php

declare(strict_types=1);

use Capell\Core\Support\Media\UploadContentPolicy;
use Illuminate\Http\UploadedFile;

/** An upload whose content is not a file on this machine, as when uploads wait on a shared disk. */
function uploadHeldOnAnotherDisk(string $name, string $contents): UploadedFile
{
    $local = UploadedFile::fake()->createWithContent($name, $contents);

    return new class($local->getPathname(), $name, $contents) extends UploadedFile
    {
        public function __construct(string $path, string $name, private readonly string $contents)
        {
            parent::__construct($path, $name, null, null, true);
        }

        public function getRealPath(): string|false
        {
            return false;
        }

        public function getContent(): string
        {
            return $this->contents;
        }
    };
}

it('reads a drawing as a drawing under any name, also when the upload waits on another disk', function (string $name, string $contents, bool $taken): void {
    $refusal = resolve(UploadContentPolicy::class)->refusalForUpload(uploadHeldOnAnotherDisk($name, $contents));

    expect($refusal === null)->toBe($taken);
})->with([
    'a drawing with a document in it, named as a bitmap' => [
        'poster.bmp',
        '<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><foreignObject/><rect width="10" height="10"/></svg>',
        false,
    ],
    'the same, named as an icon' => [
        'poster.ico',
        '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><foreignObject/><rect width="10" height="10"/></svg>',
        false,
    ],
    'a plain drawing, named as a bitmap' => [
        'poster.bmp',
        '<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>',
        true,
    ],
    'a document' => ['notes.txt', 'only words', true],
]);
