@php
    use Capell\Admin\Data\Pages\PublishPanelViewData;
    use Capell\Admin\Support\Publishing\ScheduleTime;
    use Capell\Core\Support\Dates\DisplayDate;
    use Filament\Support\Enums\IconSize;
    use Filament\Support\Icons\Heroicon;

    /** @var PublishPanelViewData $view */
    $iconClass = 'h-4 w-4 shrink-0 text-gray-400 dark:text-gray-500';
    $labelClass = 'text-gray-500 dark:text-gray-400';
    $valueClass = 'ml-auto font-medium text-gray-800 dark:text-gray-200';
@endphp

@if ($view->isPublishable())
    {{-- Live since: the date the page went live, which saving or publishing it again does not move.
         An unpublished page or a switched-off record is not live, so the same date reads
         "Published on" there. A page that was never published is described by the summary line
         above, and a live page with no recorded date shows nothing rather than a placeholder. --}}
    @if ($view->publishedAt !== null)
        <div class="flex items-center gap-2">
            @svg(Heroicon::OutlinedCheckCircle->getIconForSize(IconSize::Small), $iconClass, ['aria-hidden' => 'true'])
            <span class="{{ $labelClass }}">
                {{ $view->isOnSite() ? __('capell-admin::publish_panel.published_label') : __('capell-admin::publish_panel.published_on') }}
            </span>
            <span
                class="{{ $valueClass }}"
                title="{{ ScheduleTime::format($view->publishedAt, $view->timezone, weekday: true) }}"
            >
                {{ DisplayDate::dateTime($view->publishedAt, $view->timezone) }}
            </span>
        </div>
    @endif

    {{-- Goes live / schedule reveal (hidden once live, and once expired from people who may not schedule it again) --}}
    @if (! $isPage && ! $view->isLive() && (! $view->isExpired() || $this->schedulePublishAction->isVisible()))
        <div class="flex items-center gap-2">
            @svg(Heroicon::OutlinedClock->getIconForSize(IconSize::Small), $iconClass, ['aria-hidden' => 'true'])
            <span class="{{ $labelClass }}">
                {{ __('capell-admin::publish_panel.goes_live') }}
            </span>
            <span class="ml-auto inline-flex items-center gap-2">
                @if ($view->isScheduled() && $view->goesLiveAt !== null)
                    <span
                        class="font-medium text-amber-600 dark:text-amber-400"
                        title="{{ ScheduleTime::format($view->goesLiveAt, $view->timezone, weekday: true) }}"
                    >
                        {{ $view->goesLiveAt->diffForHumans() }}
                    </span>
                @else
                    <span class="text-gray-400 dark:text-gray-500">
                        {{ __('capell-admin::publish_panel.not_scheduled') }}
                    </span>
                @endif

                @if ($this->schedulePublishAction->isVisible())
                    <span class="-my-1">
                        {{ $this->schedulePublishAction }}
                    </span>
                @endif
            </span>
        </div>
    @endif

    {{-- Unpublishes on: only when a real date is set. Without one, managers schedule it from the
         footer menu, so the panel never shows a "Never" placeholder row. --}}
    @if (! $isPage && ($view->isLive() || $view->isScheduled()) && $view->hasScheduledUnpublish() && $view->expiresAt !== null)
        <div class="flex items-center gap-2">
            @svg(Heroicon::OutlinedCalendarDays->getIconForSize(IconSize::Small), $iconClass, ['aria-hidden' => 'true'])
            <span class="{{ $labelClass }}">
                {{ __('capell-admin::publish_panel.expires') }}
            </span>
            <span class="ml-auto inline-flex items-center gap-2">
                <span
                    class="font-medium text-gray-800 dark:text-gray-200"
                    title="{{ ScheduleTime::format($view->expiresAt, $view->timezone, weekday: true) }}"
                >
                    {{ DisplayDate::dateTime($view->expiresAt, $view->timezone) }}
                </span>
                @if ($this->setExpiryAction->isVisible())
                    <span class="-my-1">{{ $this->setExpiryAction }}</span>
                @endif
            </span>
        </div>
    @endif

    {{-- Expired notice --}}
    @if (! $isPage && $view->isExpired() && $view->expiresAt !== null)
        <div class="flex items-center gap-2">
            @svg(Heroicon::OutlinedExclamationTriangle->getIconForSize(IconSize::Small), 'text-danger-500 dark:text-danger-400 h-4 w-4 shrink-0', ['aria-hidden' => 'true'])
            <span class="{{ $labelClass }}">
                {{ __('capell-admin::publish_panel.unpublished_on') }}
            </span>
            <span
                class="{{ $valueClass }}"
                title="{{ ScheduleTime::format($view->expiresAt, $view->timezone, weekday: true) }}"
            >
                {{ DisplayDate::dateTime($view->expiresAt, $view->timezone) }}
            </span>
        </div>
    @endif
@endif
