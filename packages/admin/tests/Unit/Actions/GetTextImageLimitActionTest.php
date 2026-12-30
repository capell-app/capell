<?php

declare(strict_types=1);

use Capell\Admin\Actions\GetTextImageLimitAction;

beforeEach(function (): void {
    config()->set('files.max_upload_mb');
    config()->set('livewire.temporary_file_upload.rules');
    config()->set('livewire.temporary_file_upload.disk', 'local');
    config()->set('filesystems.disks.local.driver', 'local');
});

it('gives the smallest limit a photo has to pass', function (?int $own, string $file, string $request, array $settings, int $limit): void {
    config()->set($settings);

    expect(GetTextImageLimitAction::run($own, $file, $request))->toBe($limit);
})->with([
    'the text box' => [500, '20M', '20M', [], 500],
    'the server, for one file' => [12288, '2M', '8M', [], 2048],
    'the server, for the whole request' => [12288, '64M', '8M', [], 8176],
    'the upload rules as a list' => [null, '64M', '64M', ['livewire.temporary_file_upload.rules' => ['file', 'max:3000']], 3000],
    'the upload rules as text' => [null, '64M', '64M', ['livewire.temporary_file_upload.rules' => 'file|max:4000'], 4000],
    'the usual upload rules' => [null, '64M', '64M', [], 12288],
    'the site' => [12288, '64M', '64M', ['files.max_upload_mb' => 1.5], 1536],
    'a figure that PHP reads as 1M, with a warning' => [12288, '1.5M', '8M', [], 1024],
    'no server limit' => [6000, '0', '0', [], 6000],
    'uploads sent straight to S3' => [6000, '2M', '2M', ['filesystems.disks.local.driver' => 's3'], 6000],
]);
