<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Data\Media\ProvidedVideoDetailsData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Support\Http\OutboundHttp;
use Capell\Core\Support\Http\OutboundHttpPolicy;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\VideoFileLength;
use Capell\Core\Support\Media\VimeoVideoUrl;
use Illuminate\Http\Client\PendingRequest;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Asks YouTube or Vimeo once, from the server, for the title, picture and length of a linked video,
 * so that people get them from this site. No answer is not an error: the link still works.
 */
final class FetchProvidedVideoDetailsAction
{
    use AsFake;
    use AsObject;

    private const array PICTURE_HOSTS = ['i.ytimg.com', 'i.vimeocdn.com'];

    public function handle(ExternalVideoData $video): ProvidedVideoDetailsData
    {
        $video = ExternalVideoUrl::canonical($video);

        if (! $video instanceof ExternalVideoData) {
            return new ProvidedVideoDetailsData;
        }

        $question = match (ExternalVideoProvider::fromStored($video->provider)) {
            ExternalVideoProvider::YouTube => 'https://www.youtube.com/oembed?' . http_build_query(['format' => 'json', 'url' => 'https://www.youtube.com/watch?v=' . $video->videoId]),
            ExternalVideoProvider::Vimeo => 'https://vimeo.com/api/oembed.json?' . http_build_query(['width' => 1280, 'url' => VimeoVideoUrl::watchUrl($video)]),
            default => null,
        };

        if ($question === null) {
            return new ProvidedVideoDetailsData;
        }

        try {
            $answer = $this->request()->acceptJson()->get($question);
            $details = $answer->successful() ? $answer->json() : null;
        } catch (Throwable $throwable) {
            report($throwable);

            return new ProvidedVideoDetailsData;
        }

        $title = data_get($details, 'title');
        $named = data_get($details, 'thumbnail_url');
        $pictures = is_string($named) ? [$named] : [];

        if ($pictures !== [] && $video->provider === ExternalVideoProvider::YouTube->value) {
            // The large picture is there for most videos, the named one for all.
            array_unshift($pictures, 'https://i.ytimg.com/vi/' . $video->videoId . '/maxresdefault.jpg');
        }

        return new ProvidedVideoDetailsData(
            title: is_string($title) && trim($title) !== '' ? mb_substr(trim($title), 0, 255) : null,
            picture: $this->firstPicture($pictures),
            length: VideoFileLength::wholeSeconds(data_get($details, 'duration')),
        );
    }

    /** @param list<string> $addresses */
    private function firstPicture(array $addresses): ?string
    {
        foreach ($addresses as $address) {
            if (! in_array(parse_url($address, PHP_URL_HOST), self::PICTURE_HOSTS, true)) {
                continue;
            }

            try {
                $answer = $this->request()->accept('image/jpeg, image/png, image/webp')->get($address);

                if ($answer->successful()) {
                    return $answer->body();
                }
            } catch (Throwable $throwable) {
                report($throwable);
            }
        }

        return null;
    }

    private function request(): PendingRequest
    {
        return OutboundHttp::guarded(new OutboundHttpPolicy(schemes: ['https'], ports: [443], timeoutSeconds: 8))
            ->withUserAgent('Capell/1.0');
    }
}
