<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Data\Media\VideoCaptionsData;
use Capell\Core\Data\Media\VideoWordsData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\VimeoVideoUrl;
use Capell\Frontend\Data\VideoPlayerData;
use Capell\Frontend\Data\VideoTrackData;
use Capell\Frontend\Enums\PublicMediaKind;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Reads one video from the library for the public player, or null when it is not a video or can no
 * longer be found. Nothing it returns names a record or a place on the server.
 */
final class BuildVideoPlayerAction
{
    use AsFake;
    use AsObject;

    public function handle(Media $media, ?Language $language = null, ?string $title = null, ?MediaContract $picture = null): ?VideoPlayerData
    {
        if ($media->trashed() || ! $media->isVideo()) {
            return null;
        }

        $source = ResolvePublicMediaSourceAction::run($media, 'video', $picture);

        if ($source->url === '') {
            return null;
        }

        $media->loadMissing('translations.language');
        $link = $media->externalVideo();
        $provider = $source->kind === PublicMediaKind::ProviderFilm
            ? (ExternalVideoProvider::fromStored($link?->provider) ?? ExternalVideoProvider::File)
            : ExternalVideoProvider::File;
        // The service behind the film, also where the link leads straight to a file on its servers.
        $service = ExternalVideoUrl::service($link);
        $words = $media->videoWords($language);
        [$transcript, $transcriptLanguage] = $this->transcript($media, $words, $language);

        return new VideoPlayerData(
            provider: $provider->value,
            url: $source->url,
            watchUrl: $link instanceof ExternalVideoData ? $this->watchUrl($provider, $link, $source->url) : $source->url,
            title: $title ?? $words->title ?? $media->getName(),
            serviceName: $service?->serviceName() ?? '',
            mimeType: $source->mimeType,
            poster: $source->poster,
            // A service shows its own captions; ours belong to a file.
            tracks: $provider === ExternalVideoProvider::File ? $this->tracks($media, $language) : [],
            transcript: $transcript,
            transcriptLanguage: $transcriptLanguage,
            consentPurpose: $service?->value,
        );
    }

    private function watchUrl(ExternalVideoProvider $provider, ExternalVideoData $link, string $url): string
    {
        $video = ExternalVideoUrl::canonical($link);

        return match (true) {
            ! $video instanceof ExternalVideoData => $url,
            $provider === ExternalVideoProvider::YouTube => 'https://www.youtube.com/watch?v=' . $video->videoId,
            $provider === ExternalVideoProvider::Vimeo => VimeoVideoUrl::watchUrl($video),
            default => $url,
        };
    }

    /** @return list<VideoTrackData> the page's own language first */
    private function tracks(Media $media, ?Language $pageLanguage): array
    {
        $tracks = [];

        foreach ($media->translations as $translation) {
            $language = $this->language($translation);
            $captions = $language instanceof Language ? $media->videoWords($language)?->captions : null;
            if (! $captions instanceof VideoCaptionsData) {
                continue;
            }

            if (! $language instanceof Language) {
                continue;
            }

            $isPageLanguage = $pageLanguage instanceof Language && $pageLanguage->is($language);
            $track = new VideoTrackData(
                language: $language->code,
                label: $language->name,
                url: route('capell-frontend.video-captions', ['video' => $media->uuid, 'language' => $language->code, 'v' => $captions->version()], absolute: false),
                default: $isPageLanguage,
            );

            $isPageLanguage ? array_unshift($tracks, $track) : $tracks[] = $track;
        }

        return $tracks;
    }

    /** @return array{?string, ?string} the transcript, and its language when that is not the page's */
    private function transcript(Media $media, ?VideoWordsData $words, ?Language $pageLanguage): array
    {
        if ($words?->transcript !== null) {
            return [$words->transcript, null];
        }

        foreach ($media->translations as $translation) {
            $language = $this->language($translation);
            $transcript = $language instanceof Language ? $media->videoWords($language)?->transcript : null;

            if ($transcript !== null && (! $pageLanguage instanceof Language || ! $pageLanguage->is($language))) {
                return [$transcript, $language?->code];
            }
        }

        return [null, null];
    }

    private function language(Translation $translation): ?Language
    {
        $language = $translation->getRelationValue('language');

        return $language instanceof Language ? $language : null;
    }
}
