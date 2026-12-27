<?php

declare(strict_types=1);

use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Support\Diagnostics\Checks\UploadLimitCheck;

it('warns when PHP refuses an ordinary photo from a phone', function (string $file, string $request, bool $passes, string $shown): void {
    $result = new UploadLimitCheck(['upload_max_filesize' => $file, 'post_max_size' => $request])->check();

    expect($result->passed)->toBe($passes)
        ->and($result->severity)->toBe(DoctorCheckSeverity::Warning)
        ->and($result->message)->toContain($shown)
        ->and(str_contains((string) $result->remediation, 'upload_max_filesize'))->toBe(! $passes);
})->with([
    'the limit PHP starts with' => ['2M', '8M', false, 'up to 2 MB'],
    'a small limit on the whole request' => ['64M', '4M', false, 'up to 4 MB'],
    'room for a photo' => ['16M', '16M', true, 'up to 16 MB'],
    'no limit' => ['0', '0', true, 'no limit'],
    'a figure that PHP reads as 1G, with a warning' => ['1.5G', '1.5G', true, 'up to 1024 MB'],
]);

it('leaves the end of an install to the install', function (): void {
    expect(new UploadLimitCheck(['upload_max_filesize' => '2M', 'post_max_size' => '8M'])->check(installSummary: true)->passed)->toBeTrue();
});
