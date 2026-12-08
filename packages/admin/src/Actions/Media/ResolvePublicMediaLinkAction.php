<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Admin\Support\AuthoringLinkRequestCache;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ResolvePublicMediaLinkAction
{
    use AsFake;
    use AsObject;

    public function handle(Media $media): ?string
    {
        return AuthoringLinkRequestCache::remember(
            self::class . ':' . $media->getKey(),
            fn (SiteAccess $access): ?string => $this->resolve($media, $access),
        );
    }

    private function resolve(Media $media, SiteAccess $access): ?string
    {
        if (! Gate::allows('view', $media)
            || ! $access->scopeMedia($access->query(Media::class))->whereKey($media->getKey())->exists()) {
            return null;
        }

        if ($media->collection_name === MediaCollectionEnum::Video->value || $media->isExternalVideo()) {
            $video = $media->externalVideo();
            $parsed = $video instanceof ExternalVideoData ? ExternalVideoUrl::canonical($video) : null;

            if (! $parsed instanceof ExternalVideoData) {
                return null;
            }

            return ExternalVideoProvider::fromStored($parsed->provider) === ExternalVideoProvider::YouTube
                ? 'https://www.youtube.com/watch?v=' . $parsed->videoId
                : $this->videoFileLink($media, $parsed->url, $access);
        }

        if (config('filesystems.disks.' . $media->disk . '.visibility') !== 'public') {
            return null;
        }

        try {
            $disk = Storage::disk($media->disk);
            $path = $media->getPathRelativeToRoot();

            if (! $disk->exists($path) || $disk->getVisibility($path) !== 'public') {
                return null;
            }

            return $media->getUrl();
        } catch (FilesystemException $filesystemException) {
            // Adapter messages can contain paths, endpoint details or credentials.
            Log::warning('Unable to resolve public media link.', [
                'media_id' => $media->getKey(),
                'disk' => $media->disk,
                'exception' => $filesystemException::class,
            ]);

            return null;
        }
    }

    /**
     * A site-relative file link plays from the domain of the site the item
     * belongs to, so build it there rather than on the admin's app URL.
     */
    private function videoFileLink(Media $media, string $url, SiteAccess $access): string
    {
        if (! str_starts_with($url, '/')) {
            return $url;
        }

        $owner = $media->model;
        $site = match (true) {
            $owner instanceof Site => $owner,
            $owner instanceof Pageable => $access->query(Site::class)->find((int) $owner->getAttribute('site_id')),
            default => null,
        };
        $domain = $site instanceof Site
            ? $site->siteDomains->sortByDesc(fn (SiteDomain $domain): bool => (bool) $domain->default)->first()
            : null;

        return $domain instanceof SiteDomain ? rtrim($domain->root_url, '/') . $url : url($url);
    }
}
