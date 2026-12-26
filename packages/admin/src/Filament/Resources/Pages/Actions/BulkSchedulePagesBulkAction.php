<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Actions;

use Capell\Admin\Actions\Publishing\RunBulkPublicationTransitionAction;
use Capell\Admin\Filament\Components\Forms\ScheduleDateTimePicker;
use Capell\Admin\Support\Notifications\BulkOutcomeTitle;
use Capell\Admin\Support\Publishing\PublicationSkipReason;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Support\Publishing\SetupAdviceWarning;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\User;
use Override;

/**
 * Schedule a batch of pages to publish at a specific future date.
 *
 * Different from BulkPublishPagesBulkAction (which publishes immediately), this
 * action takes a target datetime from the confirmation modal and delegates to the
 * Core publication state machine via RunBulkPublicationTransitionAction.
 *
 * Authorization, trashed-record rejection and date validation all happen inside
 * Core and surface as typed outcomes; the notification's skip reasons are mapped
 * from those outcomes rather than re-derived here.
 */
class BulkSchedulePagesBulkAction extends BulkAction
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::bulk_actions.schedule_pages'))
            ->icon(Heroicon::OutlinedClock)
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::bulk_actions.schedule_pages_heading'))
            ->modalDescription(fn (Collection $records): string => SetupAdviceWarning::before(SetupAdviceWarning::forMany($records), (string) __('capell-admin::bulk_actions.schedule_pages_description')))
            ->schema(fn (Collection $records): array => [
                ScheduleDateTimePicker::make('publish_at')
                    ->label(__('capell-admin::bulk_actions.schedule_pages_publish_at'))
                    ->zone(fn (): string => $this->zoneFor($records))
                    ->native(false),
            ])
            ->action(function (Collection $records, array $data): void {
                /** @var User $actor */
                $actor = auth()->user();

                $publishAt = CarbonImmutable::parse((string) $data['publish_at']);

                $preview = RunBulkPublicationTransitionAction::run(
                    records: $records,
                    actor: $actor,
                    transition: PublicationTransition::SchedulePublish,
                    now: CarbonImmutable::now(),
                    requestedTime: $publishAt,
                );

                $scheduled = $preview->changed();
                $skipped = $preview->blocked() + $preview->unchanged();
                $skippedPages = [];

                foreach ($preview->records as $record) {
                    $reason = PublicationSkipReason::for($record['result'], 'already_scheduled');

                    if ($reason === null) {
                        continue;
                    }

                    $skippedPages[] = [
                        'id' => (int) $record['id'],
                        'name' => $record['label'],
                        'reason' => $reason,
                    ];
                }

                $notification = Notification::make()
                    ->title(BulkOutcomeTitle::make(trans_choice('capell-admin::bulk_actions.schedule_pages_done', $scheduled, ['count' => $scheduled]), $skipped));

                if ($skippedPages !== []) {
                    $body = collect($skippedPages)
                        ->map(fn (array $row): string => sprintf(
                            '• %s — %s',
                            $row['name'],
                            __('capell-admin::bulk_actions.schedule_pages_reason_' . $row['reason']),
                        ))
                        ->implode("\n");
                    $notification->body($body);
                }

                $scheduled > 0 ? $notification->success() : $notification->warning();
                $notification->send();
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'bulk-schedule-pages';
    }

    /**
     * One moment is chosen for every page, so it is asked for in the pages' own zone when they share one.
     *
     * @param  Collection<int, Page>  $records
     */
    private function zoneFor(Collection $records): string
    {
        $zones = SiteAccess::current()->query(Site::class)
            ->whereKey($records->pluck('site_id')->unique()->all())
            ->get()
            ->map(static fn (Site $site): string => ScheduleTime::zoneForSite($site))
            ->unique()
            ->all();

        return count($zones) === 1 ? reset($zones) : ScheduleTime::zoneForSite(null);
    }
}
