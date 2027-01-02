<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Core\Models\Media;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class MediaDuplicateIndex
{
    private const string HASH_CACHE_PREFIX = 'capell-admin.media-content-hash.';

    private const int HASH_CACHE_DAYS = 30;

    private const int CACHE_KEYS_AT_ONCE = 500;

    private const int SETTLED_AFTER_SECONDS = 60;

    /** @var array<int, true>|null */
    private ?array $duplicateIds = null;

    public function contains(Media $media): bool
    {
        return isset($this->duplicateIds()[(int) $media->getKey()]);
    }

    /** @return array<int, true> */
    private function duplicateIds(): array
    {
        if ($this->duplicateIds !== null) {
            return $this->duplicateIds;
        }

        /** @var array<int, list<Media>> $mediaBySize */
        $mediaBySize = [];

        SiteAccess::current()->scopeMedia(
            SiteAccess::current()->query(Media::class)->whereNull('deleted_at')->where('size', '>', 0),
        )
            ->select(['id', 'disk', 'size', 'file_name', 'model_type', 'model_id', 'uuid'])
            ->orderBy('id')
            ->chunkById(200, function (Collection $mediaChunk) use (&$mediaBySize): void {
                foreach ($mediaChunk as $media) {
                    if (! $media instanceof Media) {
                        continue;
                    }

                    $size = (int) $media->getAttribute('size');
                    $mediaBySize[$size][] = $media;
                }
            });

        $candidates = array_merge(...array_values(array_filter(
            $mediaBySize,
            static fn (array $sameSize): bool => count($sameSize) > 1,
        )));

        /** @var array<string, list<int>> $idsByContent */
        $idsByContent = [];

        foreach ($this->contentHashes($candidates) as $position => $hash) {
            $idsByContent[$hash][] = (int) $candidates[$position]->getKey();
        }

        $duplicateIds = [];

        foreach ($idsByContent as $ids) {
            if (count($ids) < 2) {
                continue;
            }

            foreach ($ids as $id) {
                $duplicateIds[$id] = true;
            }
        }

        return $this->duplicateIds = $duplicateIds;
    }

    /**
     * What is in each file, as a hash. Files that cannot be read are left out.
     *
     * A hash is kept under the time the file was last changed, so a changed file
     * is read again and an unchanged one is not.
     *
     * @param  list<Media>  $candidates
     * @return array<int, string> by position in the list
     */
    private function contentHashes(array $candidates): array
    {
        $cacheKeys = array_filter(array_map($this->contentCacheKey(...), $candidates));
        $known = [];

        foreach (array_chunk(array_values($cacheKeys), self::CACHE_KEYS_AT_ONCE) as $keys) {
            $known += Cache::many($keys);
        }

        $hashes = [];
        $read = [];

        foreach ($candidates as $position => $media) {
            $cacheKey = $cacheKeys[$position] ?? null;
            $hash = $cacheKey !== null ? ($known[$cacheKey] ?? null) : null;

            if (! is_string($hash)) {
                $hash = $this->contentHash($media);

                if ($hash === null) {
                    continue;
                }

                if ($cacheKey !== null) {
                    $read[$cacheKey] = $hash;
                }
            }

            $hashes[$position] = $hash;
        }

        foreach (array_chunk($read, self::CACHE_KEYS_AT_ONCE, preserve_keys: true) as $values) {
            Cache::putMany($values, now()->addDays(self::HASH_CACHE_DAYS));
        }

        return $hashes;
    }

    /** Nothing when the file is missing, or changed so lately that it could change again within the same second. */
    private function contentCacheKey(Media $media): ?string
    {
        $disk = $media->getAttribute('disk');

        if (! is_string($disk) || $disk === '') {
            return null;
        }

        try {
            $path = $media->getPathRelativeToRoot();

            if ($path === '') {
                return null;
            }

            $changedAt = Storage::disk($disk)->lastModified($path);
        } catch (Throwable) {
            return null;
        }

        if ($changedAt > now()->getTimestamp() - self::SETTLED_AFTER_SECONDS) {
            return null;
        }

        return self::HASH_CACHE_PREFIX . hash('sha256', implode('|', [$disk, $path, $media->getAttribute('size'), $changedAt]));
    }

    private function contentHash(Media $media): ?string
    {
        $disk = $media->getAttribute('disk');

        if (! is_string($disk) || $disk === '') {
            return null;
        }

        try {
            $storage = Storage::disk($disk);
            $path = $media->getPathRelativeToRoot();

            if ($path === '' || ! $storage->exists($path)) {
                return null;
            }

            return $this->hashStorageFile($storage, $path);
        } catch (Throwable) {
            return null;
        }
    }

    private function hashStorageFile(Filesystem $storage, string $path): ?string
    {
        $stream = $storage->readStream($path);

        if (! is_resource($stream)) {
            return null;
        }

        $hashContext = hash_init('sha256');

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);

                if ($chunk === false) {
                    return null;
                }

                hash_update($hashContext, $chunk);
            }

            return hash_final($hashContext);
        } finally {
            fclose($stream);
        }
    }
}
