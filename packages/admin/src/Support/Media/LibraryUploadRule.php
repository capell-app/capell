<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Admin\Actions\GetTextImageLimitAction;
use Capell\Core\Support\Media\UploadContentPolicy;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Number;
use Override;

/**
 * What the media library takes: a file that Core lets a site store, no larger than the library
 * can hold. Whoever uploads reads what is wrong before anything is stored.
 */
final readonly class LibraryUploadRule implements ValidationRule
{
    /**
     * What a picture box takes: the pictures every browser shows. A phone's HEIC is not one of them.
     *
     * @var list<string>
     */
    public const array PICTURE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/svg+xml'];

    /** The smallest of the library's own limit, the upload rules and what the server lets through. */
    public static function maximumKilobytes(): int
    {
        $libraryLimit = config('media-library.max_file_size');

        return GetTextImageLimitAction::run(is_numeric($libraryLimit) && $libraryLimit >= 1024 ? intdiv((int) $libraryLimit, 1024) : null);
    }

    public static function maximumSize(): string
    {
        return Number::fileSize(self::maximumKilobytes() * 1024, maxPrecision: 1);
    }

    public static function refusal(UploadedFile $upload): ?string
    {
        $refusal = resolve(UploadContentPolicy::class)->refusalForUpload($upload);

        if ($refusal !== null) {
            return $refusal->getMessage();
        }

        if ($upload->getSize() > self::maximumKilobytes() * 1024) {
            return (string) __('capell-admin::media.upload_file_too_large', ['file' => basename($upload->getClientOriginalName()), 'limit' => self::maximumSize()]);
        }

        return null;
    }

    #[Override]
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $refusal = $value instanceof UploadedFile ? self::refusal($value) : null;

        if ($refusal !== null) {
            $fail($refusal);
        }
    }
}
