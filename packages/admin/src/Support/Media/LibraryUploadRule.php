<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Admin\Actions\GetTextImageLimitAction;
use Capell\Core\Support\Media\UploadContentPolicy;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Number;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;

/**
 * What the media library takes: a file type it allows, no larger than it can store, and a photo
 * that opens as one. Whoever uploads reads what is wrong before anything is stored.
 */
final readonly class LibraryUploadRule implements ValidationRule
{
    /** @var list<string> Photos every browser shows, whose content PHP can read. */
    private const array PHOTO_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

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

        $name = basename($upload->getClientOriginalName());

        if ($upload->getSize() > self::maximumKilobytes() * 1024) {
            return (string) __('capell-admin::media.upload_file_too_large', ['file' => $name, 'limit' => self::maximumSize()]);
        }

        return self::isUnreadablePhoto($upload) ? (string) __('capell-admin::media.upload_file_not_a_photo', ['file' => $name]) : null;
    }

    #[Override]
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $refusal = $value instanceof UploadedFile ? self::refusal($value) : null;

        if ($refusal !== null) {
            $fail($refusal);
        }
    }

    private static function isUnreadablePhoto(UploadedFile $upload): bool
    {
        if (! in_array(strtolower($upload->getClientOriginalExtension()), self::PHOTO_EXTENSIONS, true)) {
            return false;
        }

        // Somebody who pressed twice sends the same photo again after the first press took it. The
        // upload recognises it, so a photo that is no longer there is not called damaged.
        if ($upload instanceof TemporaryUploadedFile && ! $upload->exists()) {
            return false;
        }

        return @getimagesizefromstring((string) $upload->get()) === false;
    }
}
