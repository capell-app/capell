<?php

declare(strict_types=1);

namespace Capell\Admin\Support\PageDrafts;

use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Contracts\Translatable;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Which state of a page the page form's words were typed on, kept with them and compared with the page later. */
final readonly class PageSavedState
{
    /**
     * Stored with each draft: the page's latest recorded version when the form was loaded. Never part of the form.
     * A version, not the page's saved time, because a content-only save changes the page's translations, not its row.
     */
    private const string VERSION_KEY = '_capell_page_version';

    /** Stored for a record that records no versions, such as an event: when it was last saved. */
    private const string SAVED_AT_KEY = '_capell_record_saved_at';

    public function __construct(public int $version, public ?int $savedAt) {}

    /** @param  bool  $lock  read the newest state inside a transaction, where an ordinary read may show an older one */
    public static function of(Model $record, bool $lock = false): self
    {
        $uuid = $record->getAttributes()['uuid'] ?? null;
        $times = [$record->getAttribute('updated_at')];

        // A change to the text alone leaves the record's own time as it was.
        if ($record instanceof Translatable) {
            $times[] = $record->translations()->latest('updated_at')->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())->first()?->getAttribute('updated_at');
        }

        $times = array_filter($times, static fn (mixed $time): bool => $time instanceof DateTimeInterface);

        return new self(
            is_string($uuid) && $uuid !== '' ? (int) StoredEvent::query()->where('aggregate_uuid', $uuid)->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())->max('aggregate_version') : 0,
            $times === [] ? null : max($times)->getTimestamp(),
        );
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function withoutIt(array $payload): array
    {
        return array_diff_key($payload, [self::VERSION_KEY => true, self::SAVED_AT_KEY => true]);
    }

    /** @return array<string, int|null> */
    public function toPayload(): array
    {
        return [self::VERSION_KEY => $this->version, ...($this->version === 0 ? [self::SAVED_AT_KEY => $this->savedAt] : [])];
    }

    /**
     * Whether the page was saved after the form that these words were typed in was loaded.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function isNewerThan(array $payload, ?CarbonImmutable $keptAt): bool
    {
        $base = $payload[self::VERSION_KEY] ?? null;

        // Only pages record versions. An article or event never has one, so it goes by the time.
        if (is_int($base) && ($base > 0 || $this->version > 0)) {
            return $base !== $this->version;
        }

        // An editor left open can keep words after someone else's save, so when they were written says nothing.
        if (is_int($payload[self::SAVED_AT_KEY] ?? null)) {
            return $payload[self::SAVED_AT_KEY] !== $this->savedAt;
        }

        return $this->savedAt !== null && $keptAt instanceof CarbonImmutable && $this->savedAt > $keptAt->getTimestamp();
    }
}
