<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Admin\Exceptions\MediaDerivativesFailedException;
use Capell\Admin\Support\Media\MediaDisplay;
use Capell\Core\Actions\Media\FetchProvidedVideoDetailsAction;
use Capell\Core\Actions\Media\StoreVideoPosterAction;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Data\Media\VideoPosterData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Exceptions\CaptionsFileRefusedException;
use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\BackendResolver;
use Capell\Core\Support\Media\CaptionsFile;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\MediaCropPresetRepository;
use Capell\Core\Support\Media\ResolveLinkedVideoFileSize;
use Capell\Core\Support\Media\VideoChapters;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Throwable;

final class UpdateMediaAction
{
    use AsFake;
    use AsObject;

    /**
     * Image edits are atomic: if derived files cannot be generated the metadata
     * rolls back, the previous derivatives are rebuilt on a best-effort basis,
     * and the caller can retry the same submission.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws MediaDerivativesFailedException
     */
    public function handle(Media $media, array $data): Media
    {
        MediaReviewGuard::refuseUnreviewedChange($media, includingPastedLinks: true);

        $previousCropPresetNames = $media->getCropPresetNames();
        $usesSpatieImageEditing = $media->isImage() && resolve(BackendResolver::class)->isSpatie();

        try {
            return $media->getConnection()->transaction(function () use ($media, $data, $usesSpatieImageEditing): Media {
                $this->applyChanges($media, $data, $usesSpatieImageEditing);

                return $media;
            });
        } catch (ValidationException $exception) {
            $media->refresh();

            throw $exception;
        } catch (Throwable $throwable) {
            $media->refresh();

            throw_unless($usesSpatieImageEditing, $throwable);

            $this->restoreDerivedFiles($media, $previousCropPresetNames);

            report($throwable);

            throw MediaDerivativesFailedException::afterRollback($throwable);
        }
    }

    /** @param array<string, mixed> $data */
    private function applyChanges(Media $media, array $data, bool $usesSpatieImageEditing): void
    {
        $media->name = (string) $data['name'];
        $externalVideoUrl = trim((string) ($data['external_video_url'] ?? ''));

        $linkBefore = $media->externalVideo()?->url;
        $this->applyExternalVideo($media, $externalVideoUrl);

        if ($media->isVideo()) {
            $this->applyVideoDetails($media, $data, linkChanged: $linkBefore !== $media->externalVideo()?->url);
        }

        if ($usesSpatieImageEditing) {
            $media
                ->setFocalPoint((int) $data['focal_point_x'], (int) $data['focal_point_y'])
                ->setCropPresets($this->validCropPresetNames($data['crop_presets'] ?? []));
        }

        $media->save();

        $this->syncLocalizedMetadata($media, $data['translations'] ?? []);

        if ($usesSpatieImageEditing) {
            resolve(FileManipulator::class)->createDerivedFiles(
                $media->refresh(),
                $media->getCropPresetNames(),
                withResponsiveImages: true,
            );
        }
    }

    private function applyExternalVideo(Media $media, string $externalVideoUrl): void
    {
        if ($media->isFileBacked()) {
            // An uploaded file never becomes a video through a metadata edit.
            if ($externalVideoUrl !== '') {
                throw ValidationException::withMessages([
                    'external_video_url' => __('capell-admin::media.external_video_file_backed'),
                ]);
            }

            return;
        }

        if ($externalVideoUrl === '') {
            throw ValidationException::withMessages([
                'external_video_url' => __('capell-admin::media.external_video_required'),
            ]);
        }

        $current = $media->externalVideo();

        // An unchanged link keeps its stored source exactly, so public rendering
        // that depends on it (posters, captions, legacy providers) is untouched.
        if ($current instanceof ExternalVideoData && $current->url === $externalVideoUrl) {
            return;
        }

        $externalVideo = ExternalVideoUrl::parse($externalVideoUrl);

        if (! $externalVideo instanceof ExternalVideoData) {
            throw ValidationException::withMessages([
                'external_video_url' => __('capell-admin::media.external_video_invalid'),
            ]);
        }

        $currentProvider = $media->externalVideoProvider();

        if ($currentProvider instanceof ExternalVideoProvider && ExternalVideoProvider::fromStored($externalVideo->provider) !== $currentProvider) {
            throw ValidationException::withMessages([
                'external_video_url' => MediaDisplay::providerMismatchMessage($currentProvider),
            ]);
        }

        $media->setExternalVideo($externalVideo);

        if ($currentProvider === ExternalVideoProvider::File) {
            $media->size = resolve(ResolveLinkedVideoFileSize::class)->forMedia($media) ?? 0;
        }
    }

    /**
     * The day it was filmed and its picture. A chosen picture wins; a linked video without one gets
     * the picture its service shows, copied to our own storage.
     *
     * @param  array<string, mixed>  $data
     */
    private function applyVideoDetails(Media $media, array $data, bool $linkChanged): void
    {
        if (array_key_exists('filmed_on', $data)) {
            $day = $data['filmed_on'];
            $media->setFilmedOn(is_string($day) && $day !== '' ? CarbonImmutable::parse($day) : null);
        }

        $picture = $data['poster_upload'] ?? null;

        if ($picture instanceof UploadedFile) {
            try {
                StoreVideoPosterAction::run($media, (string) $picture->get());
            } catch (RuntimeException $runtimeException) {
                throw ValidationException::withMessages(['poster_upload' => $runtimeException->getMessage()]);
            }

            return;
        }

        if ((bool) ($data['poster_remove'] ?? false)) {
            $media->setVideoPoster(null);

            return;
        }

        $video = $media->externalVideo();

        if ($video instanceof ExternalVideoData && ($linkChanged || ! $media->videoPoster() instanceof VideoPosterData)) {
            // The picture and length of the video that was linked before say nothing about this one.
            if ($linkChanged) {
                $media->setVideoPoster(null);
                $media->setVideoLength(null);
            }

            KeepVideoPictureAction::run($media, FetchProvidedVideoDetailsAction::run($video));
        }
    }

    /**
     * What a video shows and says. Words that were not sent stay as they are, so a form or tool that knows only
     * some of them never empties the rest. Captions are read and written again before they are kept.
     *
     * @param  array<array-key, mixed>  $sent
     * @param  array<array-key, mixed>  $existing
     * @return array<array-key, mixed>
     */
    private function videoWords(array $sent, array $existing, string $field): array
    {
        $words = $existing;

        foreach (['caption', 'credit', 'description', 'transcript', 'chapters'] as $key) {
            if (! array_key_exists($key, $sent)) {
                continue;
            }

            $value = is_string($sent[$key]) ? trim($sent[$key]) : '';

            if ($value === '') {
                unset($words[$key]);
            } else {
                $words[$key] = $value;
            }
        }

        $wrongChapter = VideoChapters::firstWrongLine($words['chapters'] ?? null);

        if ($wrongChapter !== null) {
            throw ValidationException::withMessages([$field . '.chapters' => __('capell-admin::media.video_chapters_invalid', ['line' => $wrongChapter])]);
        }

        if ((bool) ($sent['captions_remove'] ?? false)) {
            unset($words['captions']);
        }

        $captions = $sent['captions_upload'] ?? null;

        if ($captions instanceof UploadedFile) {
            try {
                $words['captions'] = CaptionsFile::read($captions->getClientOriginalName(), (string) $captions->get())->toArray();
            } catch (CaptionsFileRefusedException $captionsFileRefusedException) {
                throw ValidationException::withMessages([$field . '.captions_upload' => $captionsFileRefusedException->getMessage()]);
            }
        }

        return $words;
    }

    /** @param list<string> $cropPresetNames */
    private function restoreDerivedFiles(Media $media, array $cropPresetNames): void
    {
        try {
            resolve(FileManipulator::class)->createDerivedFiles(
                $media,
                $cropPresetNames,
                withResponsiveImages: true,
            );
        } catch (Throwable $throwable) {
            // The editor is already told to retry; the retry regenerates every selected preset.
            report($throwable);
        }
    }

    /** @return list<string> */
    private function validCropPresetNames(mixed $presetNames): array
    {
        if (! is_array($presetNames)) {
            return [];
        }

        $available = resolve(MediaCropPresetRepository::class)->names();

        $validPresetNames = collect($presetNames)
            ->filter(fn (mixed $name): bool => is_string($name) && in_array($name, $available, true))
            ->values()
            ->all();

        return array_values($validPresetNames);
    }

    private function syncLocalizedMetadata(Media $media, mixed $translations): void
    {
        if (! is_array($translations)) {
            return;
        }

        $seenLanguageIds = [];

        foreach ($translations as $translationData) {
            if (! is_array($translationData)) {
                continue;
            }

            $languageId = (int) ($translationData['language_id'] ?? 0);
            if ($languageId < 1) {
                continue;
            }

            if (in_array($languageId, $seenLanguageIds, true)) {
                continue;
            }

            $seenLanguageIds[] = $languageId;

            $meta = array_filter([
                'alt' => $translationData['meta']['alt'] ?? null,
                'caption' => $translationData['meta']['caption'] ?? null,
                'credit' => $translationData['meta']['credit'] ?? null,
                'decorative' => (bool) ($translationData['meta']['decorative'] ?? false),
            ], fn (mixed $value): bool => $value !== null && $value !== '');

            if (! $media->isImage()) {
                $existingTranslation = $media->translations()->where('language_id', $languageId)->first();
                $existingMeta = $existingTranslation instanceof Translation ? ($existingTranslation->meta ?? []) : [];

                // Image-only fields are absent from document forms; retain historic values.
                foreach (['alt', 'decorative'] as $key) {
                    unset($meta[$key]);

                    if (array_key_exists($key, $existingMeta)) {
                        $meta[$key] = $existingMeta[$key];
                    }
                }
            }

            if ($media->isVideo()) {
                $sent = is_array($translationData['meta'] ?? null) ? $translationData['meta'] : [];
                $meta = $this->videoWords($sent, $existingMeta ?? [], 'words.' . $languageId);
            }

            Translation::query()->updateOrCreate(
                [
                    'language_id' => $languageId,
                    'translatable_type' => $media->getMorphClass(),
                    'translatable_id' => $media->getKey(),
                ],
                [
                    'title' => $translationData['title'] ?? null,
                    'meta' => $meta,
                ],
            );
        }

        $media->translations()
            ->whereNotIn('language_id', $seenLanguageIds)
            ->delete();
    }
}
