<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Data\Pages\PageSavingData;
use Capell\Admin\Data\Pages\PageSavingLineData;
use Capell\Admin\Enums\PageStandingEnum;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Capell\Admin\Support\Pages\VisitorAccess;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Admin\Support\Publishing\SavingMoment;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The one place that decides how somebody saves a page: the main button, what its arrow holds,
 * the badge, whether there is something to preview, and the one line above the form. The page form, the visual editor and the article form all ask here,
 * so they offer the same. It only says what to show: each way of saving checks the person's rights again itself.
 *
 * @method static PageSavingData run(Model&Publishable $record, ?Authenticatable $person)
 */
final class ResolvePageSavingAction
{
    use AsFake;
    use AsObject;

    /** @param  Model&Publishable  $record  a page, or a record like one, such as an article */
    public function handle(Model&Publishable $record, ?Authenticatable $person): PageSavingData
    {
        $standing = $this->standing($record);

        // A copy in a workspace is saved and published by the extension that made it, and a page in the bin is restored first.
        if (PageReviewGuard::isStagedCopy($record) || $record->trashed()
            || ! $person instanceof Authenticatable || Gate::forUser($person)->denies('update', $record)) {
            return new PageSavingData($standing);
        }

        $stages = PageReviewGuard::requiresReview($person, $record) && PageReviewGuard::canStage($record);
        // Somebody whose changes are held in a copy works beside the page's draft, not in it.
        $draft = $stages ? null : PageDraft::of($record);
        $mayPublish = PageReviewGuard::mayPublish($person, $record);
        $line = $this->line($record, $standing, $draft, $mayPublish);

        $isLive = $standing === PageStandingEnum::Live;
        $hasPreview = ! $isLive || $draft instanceof PageDraft;

        if (! $mayPublish) {
            return $stages || $this->needsApproval($record)
                ? new PageSavingData($standing, SaveButtonEnum::SendForReview, [SaveMenuEnum::SaveDraft], $line, $hasPreview)
                : new PageSavingData($standing, SaveButtonEnum::SaveDraft, line: $line, hasPreview: $hasPreview);
        }

        $isScheduled = $isLive ? $draft?->goes_live_at !== null : $standing === PageStandingEnum::Scheduled;
        // A change to what waits for its date goes live on that date. One that missed its date waits for somebody to publish it.
        $keepsItsDate = $isLive ? $draft?->goes_live_at?->isFuture() === true : $isScheduled;
        $savesAtOnce = $isLive && ! $draft instanceof PageDraft;
        [$main, $other] = match (true) {
            $savesAtOnce => [SaveButtonEnum::Save, SaveMenuEnum::SaveAsDraft],
            $keepsItsDate => [SaveButtonEnum::SaveDraft, SaveButtonEnum::Publish],
            default => [SaveButtonEnum::Publish, SaveMenuEnum::SaveDraft],
        };

        return new PageSavingData($standing, $main, array_values(array_filter([
            $other,
            // The line has Change and Cancel then.
            $isScheduled ? null : SaveMenuEnum::Schedule,
            $isLive ? SaveMenuEnum::Unpublish : null,
        ])), $line, $hasPreview);
    }

    private function standing(Model&Publishable $record): PageStandingEnum
    {
        // A copy in a workspace has the dates of its page, and no visitor sees it.
        return PageReviewGuard::isStagedCopy($record) ? PageStandingEnum::Draft : match ($record->publishVisibilityState()) {
            PublishVisibilityStateEnum::published => PageStandingEnum::Live,
            PublishVisibilityStateEnum::scheduled => PageStandingEnum::Scheduled,
            PublishVisibilityStateEnum::draft => PageStandingEnum::Draft,
            PublishVisibilityStateEnum::expired, PublishVisibilityStateEnum::deleted => PageStandingEnum::NotLive,
        };
    }

    private function needsApproval(Model $record): bool
    {
        return app()->bound(PageApprovals::class) && resolve(PageApprovals::class)->areOnFor($record);
    }

    private function line(Model&Publishable $record, PageStandingEnum $standing, ?PageDraft $draft, bool $mayPublish): ?PageSavingLineData
    {
        $zone = ScheduleTime::zoneFor($record);
        $isLive = $standing === PageStandingEnum::Live;
        $dates = array_filter([
            'goes_live' => $isLive ? $draft?->goes_live_at : ($standing === PageStandingEnum::Scheduled ? $this->date($record, 'visible_from') : null),
            'comes_down' => $isLive || $standing === PageStandingEnum::Scheduled ? $this->date($record, 'visible_until') : null,
        ]);

        if (! $draft instanceof PageDraft && $dates === []) {
            return null;
        }

        // The run that puts it live comes every minute, so after a few of them nothing is going to happen by itself.
        $isOverdue = $isLive && $draft?->goes_live_at?->lt(now()->subMinutes(5)) === true;
        $say = static fn (string $what, string $when): string => (string) match (true) {
            $what === 'goes_live' && $isOverdue => __('capell-admin::page_saving.overdue', ['date' => $when]),
            $what === 'goes_live' => __('capell-admin::page_saving.goes_live', ['date' => $when]),
            default => __('capell-admin::page_saving.comes_down', ['date' => $when]),
        };
        $sentences = [];
        $hints = [];

        foreach ($dates as $what => $at) {
            $sentences[] = $say($what, SavingMoment::say($at, $zone));
            $hints[] = $say($what, ScheduleTime::format($at, $zone, weekday: true));
        }

        if ($draft instanceof PageDraft && ! isset($dates['goes_live'])) {
            array_unshift($sentences, (string) __('capell-admin::page_saving.waiting'));
        }

        return new PageSavingLineData(
            text: implode('. ', $sentences),
            draftBy: $draft instanceof PageDraft ? $this->draftBy($draft, $zone) : null,
            liveUrl: $isLive && $draft instanceof PageDraft ? $this->liveUrl($record) : null,
            canDiscard: $draft instanceof PageDraft,
            canChangeSchedule: $mayPublish && $dates !== [],
            hint: $hints === [] ? null : implode("\n", $hints),
        );
    }

    private function draftBy(PageDraft $draft, string $zone): string
    {
        $name = data_get($draft->savedBy, 'name');

        return (string) __('capell-admin::page_saving.draft_by', [
            'name' => is_string($name) && $name !== '' ? $name : __('capell-admin::page_saving.someone'),
            'time' => SavingMoment::say($draft->saved_at, $zone),
        ]);
    }

    private function date(Model $record, string $attribute): ?CarbonImmutable
    {
        $at = $record->getAttribute($attribute);

        return $at instanceof DateTimeInterface && CarbonImmutable::instance($at)->isFuture() ? CarbonImmutable::instance($at) : null;
    }

    private function liveUrl(Model $record): ?string
    {
        if (! $record instanceof Pageable || ! VisitorAccess::canOpen($record, $record->pageUrl)) {
            return null;
        }

        $url = PageUrlPresenter::fullUrl($record->pageUrl);

        return is_string($url) && $url !== '' ? $url : null;
    }
}
