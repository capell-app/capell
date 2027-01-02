<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Admin\Actions\GetTextImageLimitAction;
use Capell\Core\Support\Media\UploadContentPolicy;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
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

    /** 50 MB, less what a request around the file takes: a few minutes of film. */
    private const int FILM_KILOBYTES = 51_000;

    /** The smallest of the library's own limit, the upload rules and what the server lets through. */
    public static function maximumKilobytes(): int
    {
        return GetTextImageLimitAction::run(self::libraryKilobytes());
    }

    /**
     * The settings that hold uploads below the size of most films, with what each lets through in kilobytes.
     *
     * @return array<string, int>
     */
    public static function settingsBelowFilms(?string $serverFileLimit = null, ?string $serverRequestLimit = null): array
    {
        $limits = GetTextImageLimitAction::make()->settings($serverFileLimit, $serverRequestLimit);
        $library = self::libraryKilobytes();

        if ($library !== null) {
            $limits['media-library.max_file_size'] = $library;
        }

        return array_filter($limits, static fn (int $limit): bool => $limit < self::FILM_KILOBYTES);
    }

    public static function maximumSize(): string
    {
        return self::megabytes(self::maximumKilobytes()) . ' MB';
    }

    /** In the megabytes a phone or computer shows, rounded down so it never promises too much. */
    public static function megabytes(int $kilobytes): string
    {
        return (string) max(floor($kilobytes * 1024 / 100_000) / 10, 0.1);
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

    private static function libraryKilobytes(): ?int
    {
        $limit = config('media-library.max_file_size');

        return is_numeric($limit) && $limit >= 1024 ? intdiv((int) $limit, 1024) : null;
    }
}
