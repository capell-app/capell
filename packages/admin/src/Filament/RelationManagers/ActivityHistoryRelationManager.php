<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\RelationManagers;

use BackedEnum;
use Capell\Admin\Data\Activity\ActivityTimelineEntryData;
use Capell\Admin\Data\Activity\ReadableChangesData;
use Capell\Admin\Filament\Resources\Activities\Tables\ActivitiesTable;
use Capell\Admin\Support\Activity\ActivityPageAccess;
use Capell\Admin\Support\Activity\Readable\ReadableChanges;
use Capell\Admin\Support\EventSourcing\PageVersionChangeSummary;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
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

    /** Set by the page editor's History drawer, where the versions list above does the restoring. */
    #[Locked]
    public bool $inEditorDrawer = false;

    /** People first: what Capell did by itself stays out until asked for. */
    public bool $withSystem = false;

    #[Locked]
    public int $shown = self::STEP;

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

    public function revertActivityAction(): Action
    {
        return ActivitiesTable::revertAction(function (array $arguments): Activity {
            abort_if($this->inEditorDrawer, 403);

            // Only a change of this record: the number comes from the browser.
            foreach ($this->sources() as $activities) {
                $activity = $activities->whereKey($arguments['activity'] ?? null)->first();

                if ($activity instanceof Activity) {
                    return $this->withSubjects(new Collection([$activity]))->sole();
                }
            }

            abort(404);
        });
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        abort_unless(self::canViewForRecord($this->ownerRecord, $this->pageClass ?? ''), 403);

        $found = $this->newest($this->shown + 1);
        $readable = resolve(ReadableChanges::class);
        $days = [];
        // Asked once: the answer is the same for every change of this record.
        $mayRevert = ! $this->inEditorDrawer && $found->isNotEmpty() && ActivitiesTable::mayRevert($found->firstOrFail());

        foreach ($found->take($this->shown) as $activity) {
            $entry = $this->entry($activity, $readable, $mayRevert);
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
        $found = new Collection;

        // One query for the record and one for its words, so each reads straight from the index on
        // the subject. The numbers rise with time, and the index is already in their order.
        foreach ($this->sources() as $activities) {
            $found = $found->concat($activities
                ->unless($this->withSystem, ActivitiesTable::wherePeople(...))
                ->with('causer')
                ->orderByDesc('id')
                ->limit($count)
                ->get());
        }

        $found = $this->withSubjects($found->sortByDesc('id')->take($count)->values());
        $first = $found->first();

        // Every entry belongs to this one record, so one answer counts for all of them.
        return $first instanceof Activity && ! resolve(ActivityPageAccess::class)->canView($first) ? new Collection : $found;
    }

    /**
     * What is recorded on the record itself, and on its words in each language.
     *
     * @return list<Builder<Activity>>
     */
    private function sources(): array
    {
        $access = SiteAccess::current();
        $type = $this->ownerRecord->getMorphClass();
        $words = $access->query(Translation::class)
            ->withTrashed()
            ->where('translatable_type', $type)
            ->where('translatable_id', $this->ownerRecord->getKey())
            ->pluck('id');

        $own = $access->query(Activity::class)->where('subject_type', $type)->where('subject_id', $this->ownerRecord->getKey());

        return $words->isEmpty() ? [$own] : [
            $own,
            $access->query(Activity::class)->where('subject_type', (new Translation)->getMorphClass())->whereIn('subject_id', $words),
        ];
    }

    /**
     * The record is at hand, so it is not read again for each entry.
     *
     * @param  Collection<int, Activity>  $activities
     * @return Collection<int, Activity>
     */
    private function withSubjects(Collection $activities): Collection
    {
        $isOwn = fn (Activity $activity): bool => $activity->subject_type === $this->ownerRecord->getMorphClass();
        $activities->reject($isOwn)->loadMissing(['subject.language']);

        foreach ($activities as $activity) {
            if ($isOwn($activity)) {
                $activity->setRelation('subject', $this->ownerRecord);
            } elseif ($activity->subject instanceof Translation) {
                $activity->subject->setRelation('translatable', $this->ownerRecord);
            }
        }

        return $activities;
    }

    /** In the same words as the versions of a page. */
    private function sentence(ReadableChangesData $changes, string $otherwise): string
    {
        if ($changes->changes === []) {
            return Str::ucfirst($otherwise);
        }

        $summary = resolve(PageVersionChangeSummary::class);
        ['fields' => $fields, 'sentences' => $sentences] = $summary->of($changes);

        return $summary->summary($fields, $sentences);
    }

    private function entry(Activity $activity, ReadableChanges $readable, bool $mayRevert): ActivityTimelineEntryData
    {
        $changeSet = ActivitiesTable::changeSet($activity);
        $changes = $readable->from($changeSet->fields, ActivitiesTable::subjectClass($activity));
        $at = $activity->created_at;

        return new ActivityTimelineEntryData(
            id: (int) $activity->getKey(),
            day: match (true) {
                $at?->isToday() => (string) __('capell-admin::generic.today'),
                $at?->isYesterday() => (string) __('capell-admin::generic.yesterday'),
                default => DisplayDate::date($at, weekday: true),
            },
            time: DisplayDate::write($at, 'H:i'),
            sentence: $activity->event === 'updated' ? $this->sentence($changes, $changeSet->summary) : Str::ucfirst($changeSet->summary),
            person: $changeSet->actorLabel,
            changes: $changes,
            isNew: $activity->event === 'created',
            canRevert: $mayRevert && ActivitiesTable::hasSomethingToRevert($activity),
        );
    }
}
