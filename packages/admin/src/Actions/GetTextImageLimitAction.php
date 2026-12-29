<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The largest photo a text box can take, in kilobytes: the smallest of the text
 * box's own limit, the upload rules and what the server lets through. Without
 * this the browser sends a photo the server then drops without saying why.
 *
 * @method static int run(?int $ownLimit = null, ?string $serverFileLimit = null, ?string $serverRequestLimit = null)
 */
class GetTextImageLimitAction
{
    use AsFake;
    use AsObject;

    /** A photo travels inside a request that is slightly larger than the photo. */
    private const int REQUEST_WRAPPING_KILOBYTES = 16;

    private const int LIVEWIRE_DEFAULT_KILOBYTES = 12288;

    public function handle(?int $ownLimit = null, ?string $serverFileLimit = null, ?string $serverRequestLimit = null): int
    {
        $limits = array_filter([$ownLimit, ...$this->settings($serverFileLimit, $serverRequestLimit)], static fn (?int $limit): bool => $limit !== null && $limit > 0);

        return $limits === [] ? self::LIVEWIRE_DEFAULT_KILOBYTES : min($limits);
    }

    /**
     * What each setting outside the text box lets through, in kilobytes, by the name people change it under.
     *
     * @return array<string, int>
     */
    public function settings(?string $serverFileLimit = null, ?string $serverRequestLimit = null): array
    {
        $siteLimit = config('files.max_upload_mb');
        $limits = [];

        // Uploads kept in S3 go straight there and never pass through this server.
        if (! FileUploadConfiguration::isUsingS3()) {
            $limits['upload_max_filesize'] = $this->kilobytes($serverFileLimit ?? (string) ini_get('upload_max_filesize'));
            $request = $this->kilobytes($serverRequestLimit ?? (string) ini_get('post_max_size'));
            $limits['post_max_size'] = $request > 0 ? max(1, $request - self::REQUEST_WRAPPING_KILOBYTES) : null;
        }

        $limits['files.max_upload_mb'] = is_numeric($siteLimit) ? (int) ((float) $siteLimit * 1024) : null;
        $limits['livewire.temporary_file_upload.rules'] = $this->uploadRuleLimit();

        return array_filter($limits, static fn (?int $limit): bool => $limit !== null && $limit > 0);
    }

    private function uploadRuleLimit(): ?int
    {
        $rules = config('livewire.temporary_file_upload.rules');

        if (blank($rules)) {
            return self::LIVEWIRE_DEFAULT_KILOBYTES;
        }

        foreach (is_string($rules) ? explode('|', $rules) : Arr::wrap($rules) as $rule) {
            if (is_string($rule) && preg_match('/^max:(\d+)$/', $rule, $limit) === 1) {
                return (int) $limit[1];
            }
        }

        return null;
    }

    private function kilobytes(string $setting): int
    {
        // PHP reads 1.5G as 1G with a warning, which must not stop the screen.
        return intdiv(@ini_parse_quantity($setting), 1024);
    }
}
