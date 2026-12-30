<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\RelationManagers;

use BackedEnum;
use Capell\Admin\Data\Activity\ActivityChangeSetData;
use Capell\Admin\Data\Activity\ActivityTimelineEntryData;
use Capell\Admin\Data\Activity\ReadableChangesData;
use Capell\Admin\Filament\Resources\Activities\Tables\ActivitiesTable;
use Capell\Admin\Support\Activity\ActivityChangeSetBuilderResolver;
use Capell\Admin\Support\Activity\ActivityPageAccess;
use Capell\Admin\Support\Activity\DefaultActivityChangeSetBuilder;
use Capell\Admin\Support\Activity\Readable\ReadableChanges;
use Capell\Admin\Support\EventSourcing\PageVersionChangeSummary;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Override;
use Spatie\Activitylog\Models\Activity;

/** What happened to one record, newest first and by day. It opens from the record's menu, never as a tab. */
final class ActivityHistoryRelationManager extends RelationManager
{
    private const int STEP = 20;

    /** People first: what Capell did by itself stays out until asked for. */
    public bool $withSystem = false;

    #[Locked]
    public int $shown = self::STEP;

    protected bool $hasSeveralLanguages = false;

    protected static string $relationship = 'activities';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedClock;

    protected string $view = 'capell-admin::activity.timeline';

    #[Override]
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('capell-admin::activity.relation_title');
    }

    public function show(bool $withSystem): void
    {
        $this->withSystem = $withSystem;
        $this->shown = self::STEP;
    }

    public function showMore(): void
    {
        $this->shown += self::STEP;
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        abort_unless(self::canViewForRecord($this->ownerRecord, $this->pageClass ?? ''), 403);

        $found = $this->newest($this->shown + 1);
        $readable = resolve(ReadableChanges::class);
        $days = [];

        foreach ($found->take($this->shown) as $activity) {
            $entry = $this->entry($activity, $readable);

            if (! $entry instanceof ActivityTimelineEntryData) {
                continue;
            }

            $days[$entry->day][] = $entry;
        }

        return [
            'days' => $days,
            'hasMore' => $found->count() > $this->shown,
        ];
    }

    /** @return Collection<int, Activity> */
    private function newest(int $count): Collection
    {
        $access = SiteAccess::current();
        $type = $this->ownerRecord->getMorphClass();
        // Its words in each language, also of a language that was taken away.
        $words = $access->query(Translation::class)
            ->withTrashed()
            ->with('language')
            ->where('translatable_type', $type)
            ->where('translatable_id', $this->ownerRecord->getKey())
            ->get()
            ->keyBy('id');
        $this->hasSeveralLanguages = $words->count() > 1;

        // One query for the record and one for its words, so each reads straight from the index on
        // the subject. The numbers rise with time, and the index is already in their order.
        $found = $this->read($access->query(Activity::class)->where('subject_type', $type)->where('subject_id', $this->ownerRecord->getKey()), $count);

        if ($words->isNotEmpty()) {
            // These words were read through SiteAccess just now, which leaves out what is recorded on deleted ones.
            $found = $found->concat($this->read(Activity::query()->where('subject_type', (new Translation)->getMorphClass())->whereIn('subject_id', $words->keys()), $count));
        }

        $found = $found->sortByDesc('id')->take($count)->values();

        // The record is at hand, so it is not read again for each entry.
        foreach ($found as $activity) {
            $word = $activity->subject_type === $type ? null : $words->get($activity->subject_id);
            $word?->setRelation('translatable', $this->ownerRecord);
            $activity->setRelation('subject', $word ?? $this->ownerRecord);
        }

        $first = $found->first();

        // Every entry belongs to this one record, so one answer counts for all of them.
        return $first instanceof Activity && ! resolve(ActivityPageAccess::class)->canView($first) ? new Collection : $found;
    }

    /**
     * @param  Builder<Activity>  $activities
     * @return Collection<int, Activity>
     */
    private function read(Builder $activities, int $count): Collection
    {
        return $activities
            ->unless($this->withSystem, ActivitiesTable::wherePeople(...))
            ->with('causer')
            ->orderByDesc('id')
            ->limit($count)
            ->get();
    }

    private function entry(Activity $activity, ReadableChanges $readable): ?ActivityTimelineEntryData
    {
        $changeSet = $this->changeSet($activity);

        if (! $changeSet instanceof ActivityChangeSetData) {
            return null;
        }

        $changes = $readable->from($changeSet->fields, ($activity->subject ?? $this->ownerRecord)::class);
        // In the time zone of the panel, as the versions beside it.
        $at = $activity->created_at?->setTimezone(FilamentTimezone::get());

        return new ActivityTimelineEntryData(
            id: (int) $activity->getKey(),
            day: match (true) {
                $at?->isToday() => (string) __('capell-admin::generic.today'),
                $at?->isYesterday() => (string) __('capell-admin::generic.yesterday'),
                default => DisplayDate::date($at, weekday: true),
            },
            time: DisplayDate::write($at, 'H:i'),
            sentence: $this->sentence($activity, $changes, $changeSet->summary),
            person: $changeSet->actorLabel,
            changes: $changes,
            isNew: $activity->event === 'created',
        );
    }

    /** Nothing where the builder of an extension keeps an entry to itself. */
    private function changeSet(Activity $activity): ?ActivityChangeSetData
    {
        $builder = resolve(ActivityChangeSetBuilderResolver::class)->resolve($activity);

        if ($builder instanceof DefaultActivityChangeSetBuilder) {
            return $builder->buildScoped($activity);
        }

        try {
            return $builder->build($activity);
        } catch (AuthorizationException) {
            return null;
        }
    }

    private function sentence(Activity $activity, ReadableChangesData $changes, string $summary): string
    {
        $language = $activity->subject instanceof Translation ? $activity->subject->language?->name : null;

        if (filled($language) && in_array($activity->event, ['created', 'deleted', 'restored'], true)) {
            return $activity->event === 'deleted'
                ? (string) __('capell-admin::activity.language_removed', ['language' => $language])
                : (string) __('capell-admin::activity.language_added', ['language' => $language]);
        }

        if ($activity->event !== 'updated' || $changes->changes === []) {
            return Str::ucfirst($summary);
        }

        // In the same words as the versions of a page.
        $words = resolve(PageVersionChangeSummary::class);
        ['fields' => $fields, 'sentences' => $sentences] = $words->of($changes);
        $sentence = $words->summary($fields, $sentences);

        return filled($language) && $this->hasSeveralLanguages ? sprintf('%s (%s)', $sentence, $language) : $sentence;
    }
}
