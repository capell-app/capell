<?php

declare(strict_types=1);

namespace Capell\Core\Models;

use Capell\Core\Casts\OrderedJson;
use Capell\Core\Concerns\HasCapellMedia;
use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Contracts\Media\HasMediaContract;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;
use Spatie\MediaLibrary\HasMedia;

/**
 * The changes to a page, or to a record like one, that are saved and not live. There is one for each page, shared
 * by everybody who may change it, and it stays until somebody publishes it or throws it away.
 *
 * Only the admin reads it. What visitors get never does: not the pages, search, the sitemap, feeds or stored pages.
 *
 * A {@see PageDraftPart} puts each part live. A picture added to the draft is a file of the draft itself
 * until it is published.
 *
 * @property int $id
 * @property int $site_id
 * @property string $record_type
 * @property int $record_id
 * @property int|string|null $started_by
 * @property int|string|null $saved_by
 * @property string $revision
 * @property array<string, array<array-key, mixed>> $parts
 * @property CarbonImmutable $saved_at
 * @property CarbonImmutable|null $goes_live_at when it goes live by itself; only the draft of a page that is live has one
 * @property int|string|null $scheduled_by whoever chose that moment, and with whose rights it goes live
 * @property-read (Model&Authenticatable)|null $startedBy
 * @property-read (Model&Authenticatable)|null $savedBy
 * @property-read (Model&Authenticatable)|null $scheduledBy
 */
final class PageDraft extends Model implements HasMedia, HasMediaContract
{
    use HasCapellMedia;
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['site_id', 'record_type', 'record_id', 'started_by', 'saved_by', 'revision', 'parts', 'saved_at', 'goes_live_at', 'scheduled_by'];

    /** @param  bool  $lock  read the newest one for a change to it; inside a transaction an ordinary read may show an older one */
    public static function of(Model $record, bool $lock = false): ?self
    {
        return self::query()
            ->where('record_type', $record->getMorphClass())
            ->where('record_id', $record->getKey())
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->first();
    }

    /** @return array<array-key, mixed>|null */
    public function part(string $key): ?array
    {
        return $this->parts[$key] ?? null;
    }

    /** @return BelongsTo<Model, $this> */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo($this->userModel(), 'started_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function savedBy(): BelongsTo
    {
        return $this->belongsTo($this->userModel(), 'saved_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function scheduledBy(): BelongsTo
    {
        return $this->belongsTo($this->userModel(), 'scheduled_by');
    }

    /** Whether the moment it goes live by itself has come. */
    public function isDue(): bool
    {
        return $this->goes_live_at?->isFuture() === false;
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return ['parts' => OrderedJson::class, 'saved_at' => 'immutable_datetime', 'goes_live_at' => 'immutable_datetime'];
    }

    /** @return class-string<Model> */
    private function userModel(): string
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $model;
    }
}
