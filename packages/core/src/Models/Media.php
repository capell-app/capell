<?php

declare(strict_types=1);

namespace Capell\Core\Models;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Data\Media\VideoPosterData;
use Capell\Core\Data\Media\VideoWordsData;
use Capell\Core\Database\Factories\MediaFactory;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Concerns\HasAssets;
use Capell\Core\Models\Concerns\HasTranslations;
use Capell\Core\Models\Contracts\Translatable;
use Capell\Core\Observers\MediaPropertyReferenceObserver;
use Capell\Core\Observers\MediaReviewObserver;
use Capell\Core\Observers\VideoPosterObserver;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\LocalizedMediaMetadata;
use Capell\Core\Support\Media\LocalizedMediaMetadataResolver;
use Capell\Core\Support\Media\MediaCropPresetRepository;
use Capell\Core\Support\Media\VideoFileLength;
use Capell\Core\Support\Media\VimeoVideoUrl;
use Capell\Core\Support\Properties\PropertyMediaUsage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Override;
use Spatie\MediaLibrary\MediaCollections\Models\Collections\MediaCollection;

/**
 * @property int $id
 * @property string $model_type
 * @property int $model_id
 * @property string|null $uuid
 * @property string $collection_name
 * @property string $name
 * @property string $file_name
 * @property string|null $mime_type
 * @property string $disk
 * @property string|null $conversions_disk
 * @property int $size
 * @property array<array-key, mixed> $manipulations
 * @property array<array-key, mixed> $custom_properties
 * @property array<array-key, mixed> $generated_conversions
 * @property array<array-key, mixed> $responsive_images
 * @property int|null $order_column
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read mixed $extension
 * @property-read mixed $human_readable_size
 * @property-read Model $model
 * @property-read mixed $original_url
 * @property-read mixed $preview_url
 * @property-read mixed $type
 *
 * @method static MediaCollection<int, static> all($columns = ['*'])
 * @method static MediaFactory factory($count = null, $state = [])
 * @method static MediaCollection<int, static> get($columns = ['*'])
 * @method static Builder<static>|Media newModelQuery()
 * @method static Builder<static>|Media newQuery()
 * @method static Builder<static>|Media ordered()
 * @method static Builder<static>|Media query()
 * @method static Builder<static>|Media whereCollectionName($value)
 * @method static Builder<static>|Media whereConversionsDisk($value)
 * @method static Builder<static>|Media whereCreatedAt($value)
 * @method static Builder<static>|Media whereCustomProperties($value)
 * @method static Builder<static>|Media whereDisk($value)
 * @method static Builder<static>|Media whereFileName($value)
 * @method static Builder<static>|Media whereGeneratedConversions($value)
 * @method static Builder<static>|Media whereId($value)
 * @method static Builder<static>|Media whereManipulations($value)
 * @method static Builder<static>|Media whereMimeType($value)
 * @method static Builder<static>|Media whereModelId($value)
 * @method static Builder<static>|Media whereModelType($value)
 * @method static Builder<static>|Media whereName($value)
 * @method static Builder<static>|Media whereOrderColumn($value)
 * @method static Builder<static>|Media whereResponsiveImages($value)
 * @method static Builder<static>|Media whereSize($value)
 * @method static Builder<static>|Media whereUpdatedAt($value)
 * @method static Builder<static>|Media whereUuid($value)
 *
 * @mixin Model
 */
#[ObservedBy([MediaReviewObserver::class, MediaPropertyReferenceObserver::class, VideoPosterObserver::class])]
class Media extends \Spatie\MediaLibrary\MediaCollections\Models\Media implements MediaContract, Translatable
{
    use HasAssets;

    /** @use HasFactory<MediaFactory> */
    use HasFactory;

    use HasTranslations;

    // Soft-delete window: physical files stay on disk until
    // PurgeSoftDeletedMediaCommand reclaims them after a grace period.
    // Gives editors recovery time for accidental deletes.
    use SoftDeletes;

    protected static string $factory = MediaFactory::class;

    #[Override]
    public function getTable(): string
    {
        $table = parent::getTable();

        return $table === 'media' ? (string) config('capell.database.external_tables.media', 'media') : $table;
    }

    /**
     * @param  array<string, mixed>|null  $attr
     */
    public function onCloning(self $src, ?bool $child = null, ?array $attr = null): void
    {
        $this->uuid = (string) Str::uuid();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getMimeType(): string
    {
        return (string) $this->mime_type;
    }

    public function getWidth(): ?int
    {
        $value = $this->getCustomProperty('width');

        return $value === null ? null : (int) $value;
    }

    public function getHeight(): ?int
    {
        $value = $this->getCustomProperty('height');

        return $value === null ? null : (int) $value;
    }

    public function hasConversion(string $conversion): bool
    {
        return $this->hasGeneratedConversion($conversion);
    }

    public function localizedMetadata(int|string|Language|null $language = null): LocalizedMediaMetadata
    {
        return resolve(LocalizedMediaMetadataResolver::class)->for($this, $language);
    }

    public function getAltText(int|string|Language|null $language = null): ?string
    {
        $metadata = $this->localizedMetadata($language);

        return $metadata->decorative ? '' : $metadata->alt;
    }

    public function getCaption(int|string|Language|null $language = null): ?string
    {
        return $this->localizedMetadata($language)->caption;
    }

    public function getCredit(int|string|Language|null $language = null): ?string
    {
        return $this->localizedMetadata($language)->credit;
    }

    public function isDecorative(int|string|Language|null $language = null): bool
    {
        return $this->localizedMetadata($language)->decorative;
    }

    public function isImage(): bool
    {
        return is_string($this->mime_type) && str_starts_with($this->mime_type, 'image/');
    }

    public function isExternalVideo(): bool
    {
        return $this->externalVideo() instanceof ExternalVideoData;
    }

    /**
     * Whether this record's identity is an uploaded file rather than an external video source.
     */
    public function isFileBacked(): bool
    {
        return ! $this->isExternalVideo() && ! in_array($this->mime_type, ['video/youtube', 'video/vimeo'], true);
    }

    public function externalVideo(): ?ExternalVideoData
    {
        $data = data_get($this->custom_properties, 'capell.video');

        return is_array($data) ? ExternalVideoData::fromArray($data) : null;
    }

    public function setExternalVideo(ExternalVideoData $video): self
    {
        $properties = $this->custom_properties;
        data_set($properties, 'capell.video', $video->toArray());
        $this->custom_properties = $properties;
        $this->collection_name = MediaCollectionEnum::Video->value;
        $provider = ExternalVideoProvider::fromStored($video->provider) ?? ExternalVideoProvider::YouTube;
        $this->mime_type = $provider->mimeType($video->url);
        $this->file_name = $provider === ExternalVideoProvider::File
            ? basename((string) parse_url($video->url, PHP_URL_PATH))
            : $video->videoId . '.' . $provider->value;

        // A provider-hosted video has no bytes here; a file link keeps the size
        // resolved for it (see ResolveLinkedVideoFileSize), 0 meaning unknown.
        $this->size = $provider === ExternalVideoProvider::File ? (int) $this->size : 0;

        return $this;
    }

    public function externalVideoProvider(): ?ExternalVideoProvider
    {
        return ExternalVideoProvider::fromStored($this->externalVideo()?->provider);
    }

    /** Whether the item is a film, uploaded or linked. */
    public function isVideo(): bool
    {
        if ($this->isExternalVideo()) {
            return true;
        }

        return is_string($this->mime_type) && str_starts_with($this->mime_type, 'video/');
    }

    /** The picture shown before the film plays, kept on our own storage. */
    public function videoPoster(): ?VideoPosterData
    {
        return VideoPosterData::fromStored(data_get($this->custom_properties, 'capell.poster'));
    }

    public function setVideoPoster(?VideoPosterData $poster): self
    {
        return $this->setVideoProperty('poster', $poster?->toArray());
    }

    /** How long the film plays, in seconds; null when neither its file nor its service says. */
    public function videoLength(): ?int
    {
        return VideoFileLength::wholeSeconds(data_get($this->custom_properties, 'capell.length'));
    }

    public function setVideoLength(?int $seconds): self
    {
        return $this->setVideoProperty('length', $seconds);
    }

    /** The day the film was made, not the day it was added. */
    public function filmedOn(): ?CarbonImmutable
    {
        $day = data_get($this->custom_properties, 'capell.filmed_on');

        return is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? CarbonImmutable::parse($day) : null;
    }

    public function setFilmedOn(?CarbonImmutable $day): self
    {
        return $this->setVideoProperty('filmed_on', $day?->format('Y-m-d'));
    }

    /** What the film shows and says in one language; null when nobody has written anything in it. */
    public function videoWords(int|string|Language|null $language = null): ?VideoWordsData
    {
        return resolve(LocalizedMediaMetadataResolver::class)->videoWords($this, $language);
    }

    public function clearExternalVideo(): self
    {
        $properties = $this->custom_properties;
        data_forget($properties, 'capell.video');
        $this->custom_properties = $properties;

        return $this;
    }

    /**
     * @return array{x: int, y: int}
     */
    public function getFocalPoint(): array
    {
        return [
            'x' => $this->normalizePercentage(data_get($this->custom_properties, 'capell.focal.x', 50)),
            'y' => $this->normalizePercentage(data_get($this->custom_properties, 'capell.focal.y', 50)),
        ];
    }

    public function setFocalPoint(int $x, int $y): self
    {
        $properties = $this->custom_properties;

        data_set($properties, 'capell.focal', [
            'x' => $this->normalizePercentage($x),
            'y' => $this->normalizePercentage($y),
        ]);

        $this->custom_properties = $properties;

        return $this;
    }

    /**
     * @return array<string, array{focal: array{x: int, y: int}, updated_at: string|null}>
     */
    public function getCropPresets(): array
    {
        $presets = data_get($this->custom_properties, 'capell.crops', []);

        if (! is_array($presets)) {
            return [];
        }

        return collect($presets)
            ->mapWithKeys(function (mixed $preset, string|int $name): array {
                if (! is_string($name) || ! is_array($preset)) {
                    return [];
                }

                return [
                    $name => [
                        'focal' => [
                            'x' => $this->normalizePercentage(data_get($preset, 'focal.x', data_get($this->getFocalPoint(), 'x'))),
                            'y' => $this->normalizePercentage(data_get($preset, 'focal.y', data_get($this->getFocalPoint(), 'y'))),
                        ],
                        'updated_at' => is_string($preset['updated_at'] ?? null) ? $preset['updated_at'] : null,
                    ],
                ];
            })
            ->all();
    }

    /**
     * @param  list<string>  $presetNames
     */
    public function setCropPresets(array $presetNames): self
    {
        $properties = $this->custom_properties;
        $focal = $this->getFocalPoint();
        $timestamp = now()->toISOString();
        $crops = [];

        foreach (array_values(array_unique($presetNames)) as $presetName) {
            if ($presetName === '') {
                continue;
            }

            $crops[$presetName] = [
                'focal' => $focal,
                'updated_at' => $timestamp,
            ];
        }

        data_set($properties, 'capell.crops', $crops);

        $this->custom_properties = $properties;

        return $this;
    }

    /**
     * Whether an editor has stored a crop preset selection, including an explicitly empty one.
     */
    public function hasCropPresetSelection(): bool
    {
        return is_array(data_get($this->custom_properties, 'capell.crops'));
    }

    /**
     * @return list<string>
     */
    public function getCropPresetNames(): array
    {
        // Follow the registered preset order: JSON columns (MySQL) reorder stored object keys.
        $names = array_keys($this->getCropPresets());
        $registered = array_values(array_intersect(resolve(MediaCropPresetRepository::class)->names(), $names));
        $unregistered = array_values(array_diff($names, $registered));
        sort($unregistered, SORT_STRING);

        return [...$registered, ...$unregistered];
    }

    /**
     * @return array{x: int, y: int}
     */
    public function getFocalPointForConversion(string $conversion): array
    {
        $crop = $this->getCropPresets()[$conversion]['focal'] ?? null;

        if (is_array($crop)) {
            return [
                'x' => $this->normalizePercentage($crop['x']),
                'y' => $this->normalizePercentage($crop['y']),
            ];
        }

        return $this->getFocalPoint();
    }

    /**
     * A linked film has no file on our storage: its address is the link itself,
     * read again with its provider's rules so a tampered record gets none.
     */
    #[Override]
    public function getUrl(string $conversionName = ''): string
    {
        $stored = $conversionName === '' ? $this->externalVideo() : null;

        if (! $stored instanceof ExternalVideoData) {
            return parent::getUrl($conversionName);
        }

        $video = ExternalVideoUrl::canonical($stored);

        return match (ExternalVideoProvider::fromStored($video?->provider)) {
            ExternalVideoProvider::YouTube => 'https://www.youtube.com/watch?v=' . $video?->videoId,
            ExternalVideoProvider::Vimeo => $video instanceof ExternalVideoData ? VimeoVideoUrl::watchUrl($video) : '',
            ExternalVideoProvider::File => (string) $video?->url,
            null => '',
        };
    }

    #[Override]
    public function getFullUrl(string $conversionName = ''): string
    {
        $url = $this->getUrl($conversionName);

        // url('') is the home page, which is not this item's address.
        return $url === '' ? '' : url($url);
    }

    /**
     * External videos intentionally have no file on the configured storage
     * disk. Spatie's default accessor would manufacture a `/storage/*.youtube`
     * URL from their bookkeeping filename, which an image column then requests
     * as though it were an uploaded asset. Use a canonical provider thumbnail
     * for that presentation-only accessor while retaining the external video
     * source data for renderers. Reparse the persisted source URL before using
     * it, so malformed metadata cannot make an admin browser request an
     * arbitrary thumbnail origin.
     *
     * @return Attribute<string, never>
     */
    #[Override]
    protected function originalUrl(): Attribute
    {
        return Attribute::get(function (): string {
            $video = $this->externalVideo();

            if ($video instanceof ExternalVideoData) {
                $picture = $this->videoPoster()?->url();

                if ($picture !== null) {
                    return $picture;
                }

                // A file link has no provider thumbnail; never manufacture a storage URL for it.
                return ExternalVideoUrl::canonical($video)->thumbnailUrl ?? '';
            }

            return parent::getUrl();
        });
    }

    /**
     * How many records use this media item: AssetAttachment rows plus each
     * page or term whose property values point at it.
     *
     * Surfaces in the MediaResource list so editors can see at a glance
     * whether deleting an image will break N pages — the most common
     * "I deleted it by accident, now everything's missing" footgun.
     */
    /** @return Attribute<int, never> */
    protected function usageCount(): Attribute
    {
        return Attribute::make(get: fn (): int => AssetAttachment::query()
            ->where('asset_type', $this->getMorphClass())
            ->where('asset_id', (string) $this->getKey())
            ->count()
            + PropertyMediaUsage::count(
                PagePropertyValue::query()->where('media_id', $this->getKey()),
                TermPropertyValue::query()->where('media_id', $this->getKey()),
            ));
    }

    private function setVideoProperty(string $name, mixed $value): self
    {
        $properties = $this->custom_properties;

        if ($value === null) {
            data_forget($properties, 'capell.' . $name);
        } else {
            data_set($properties, 'capell.' . $name, $value);
        }

        $this->custom_properties = $properties;

        return $this;
    }

    private function normalizePercentage(mixed $value): int
    {
        if (! is_numeric($value)) {
            return 50;
        }

        return max(0, min(100, (int) round((float) $value)));
    }
}
