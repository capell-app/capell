@php
    use Capell\Admin\Support\Publishing\ScheduleTime;
    use Capell\Core\Support\Dates\DisplayDate;
    use Filament\Support\Enums\IconSize;
    use Filament\Support\Icons\Heroicon;

    $view = $this->viewData;
    $status = $view->status;
    // One badge: the lifecycle status, unless the record is switched off, which overrides it.
    $showsLifecycle = $view->isPublishable() && (! $view->isStatusable() || $view->isEnabled());
    // The top of a page's form says the rest.
    $isPage = $this->isPage();
    $showsRows = $view->isPublishable()
        && ($view->publishedAt !== null || (! $isPage && (! $view->isLive() || ($view->hasScheduledUnpublish() && $view->expiresAt !== null))));
@endphp

{{-- Filament's own section frame, as on the settings card below it: the ring-1 utility
     loses its border when a plugin stylesheet ships older Tailwind ring variables. --}}
<div
    class="capell-publish-status-panel fi-section overflow-hidden"
    aria-labelledby="publish-status-panel-title"
>
    {{-- Header: title + status pill --}}
    <div class="flex items-center justify-between gap-3 px-4 py-3">
        <h3
            id="publish-status-panel-title"
            class="text-sm font-semibold text-gray-950 dark:text-white"
        >
            {{ __('capell-admin::publish_panel.title') }}
        </h3>

        <div class="flex flex-wrap items-center justify-end gap-1.5">
            @if ($isPage && $showsLifecycle)
                {{-- The badge is beside the name. --}}
            @elseif ($showsLifecycle)
                <x-filament::badge
                    :color="$status->getColor()"
                    :icon="$status->getIcon()"
                >
                    {{ $status->getLabel() }}
                </x-filament::badge>
            @else
                <x-filament::badge
                    :color="$view->isEnabled() ? 'success' : 'gray'"
                    :icon="$view->isEnabled() ? 'heroicon-m-check-circle' : 'heroicon-m-pause-circle'"
                >
                    {{ $view->isEnabled() ? __('capell-admin::publish_panel.status_active') : __('capell-admin::publish_panel.status_inactive') }}
                </x-filament::badge>
            @endif
        </div>
    </div>

    {{-- Summary rows, then anything stopping publication. Passing checks say nothing. --}}
    @if ($showsRows || $this->blockers !== [] || $this->imagesMissingAlt > 0)
        <div
            class="space-y-2.5 border-t border-gray-100 px-4 py-3 text-sm dark:border-white/10"
        >
            {{-- A live page needs no sentence: the badge and the date rows already say it. --}}
            @if (! $isPage && $view->isPublishable() && ! $view->isLive())
                <p
                    class="text-gray-950 dark:text-white"
                    data-publish-summary
                >
                    @if ($view->isScheduled() && $view->goesLiveAt !== null)
                        {{ __('capell-admin::publish_panel.summary_scheduled', ['date' => ScheduleTime::format($view->goesLiveAt, $view->timezone)]) }}
                    @elseif ($this->isWaitingForReview)
                        {{ __('capell-admin::publish_panel.summary_in_review') }}
                    @elseif ($view->isExpired())
                        {{ __('capell-admin::publish_panel.summary_off_site') }}
                    @else
                        {{ __('capell-admin::publish_panel.summary_not_live') }}
                    @endif
                </p>
            @endif

            @include('capell-admin::livewire.partials.publish-status-rows', ['view' => $view, 'isPage' => $isPage])

            @if ($this->blockers !== [])
                <div data-publish-blockers>
                    <p
                        class="text-danger-600 dark:text-danger-400 flex items-center gap-2 font-medium"
                    >
                        @svg(Heroicon::ExclamationTriangle->getIconForSize(IconSize::Small), 'h-4 w-4 shrink-0', ['aria-hidden' => 'true'])
                        {{ trans_choice('capell-admin::publish_panel.readiness_to_fix', count($this->blockers), ['count' => count($this->blockers)]) }}
                    </p>
                    <ul
                        class="mt-2 list-disc space-y-2 pl-5 text-gray-700 dark:text-gray-300"
                    >
                        @foreach ($this->blockers as $blocker)
                            <li>
                                {{ $blocker['message'] }}
                                <span
                                    class="block text-xs"
                                    >{{ $blocker['fix'] }}</span
                                >
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- A warning, not a blocker: the page can still be published. --}}
            @if ($this->imagesMissingAlt > 0)
                <p
                    class="text-warning-700 dark:text-warning-400 flex items-start gap-2"
                    data-publish-warning-missing-alt
                >
                    @svg(Heroicon::ExclamationCircle->getIconForSize(IconSize::Small), 'mt-0.5 h-4 w-4 shrink-0', ['aria-hidden' => 'true'])
                    <span>
                        {{ trans_choice('capell-admin::publish_panel.warning_missing_alt', $this->imagesMissingAlt, ['count' => $this->imagesMissingAlt]) }}
                    </span>
                </p>
            @endif
        </div>
    @endif

    {{-- Extension slots injected by PublishPanelExtender implementations --}}
    @foreach ($this->extensions as $extension)
        <div class="border-t border-gray-100 px-4 py-3 dark:border-white/10">
            {!! $extension !!}
        </div>
    @endforeach

    {{-- Footer action bar: compact dropdown for narrow sidebar panels, or the single
         activate/deactivate button on a record with no publish lifecycle. A page's
         editor has these in its Publish button's menu instead. --}}
    @if ($this->showsActionBar())
        <div
            class="border-t border-gray-100 bg-gray-50/80 px-4 py-3 dark:border-white/10 dark:bg-white/5"
        >
            @if (! $view->isPublishable())
                <div
                    class="w-full [&_.fi-btn]:w-full [&_.fi-btn]:justify-center"
                >
                    {{ $this->toggleStatusAction }}
                </div>
            @elseif ($this->publishNowAction->isVisible()
                     || $this->unpublishAction->isVisible()
                     || $this->revertToDraftAction->isVisible()
                     || $this->scheduleUnpublishAction->isVisible()
                     || $this->cancelScheduledUnpublishAction->isVisible()
                     || $this->toggleStatusAction->isVisible())
                <div
                    class="w-full [&_.fi-btn]:w-full [&_.fi-btn]:justify-center"
                >
                    <x-filament-actions::group
                        :actions="
                            [
                                $this->publishNowAction,
                                $this->unpublishAction,
                                $this->revertToDraftAction,
                                $this->scheduleUnpublishAction,
                                $this->cancelScheduledUnpublishAction,
                                $this->toggleStatusAction,
                            ]
                        "
                        :label="__('capell-admin::publish_panel.publishing_actions')"
                        :tooltip="__('capell-admin::publish_panel.publishing_actions')"
                        :button="true"
                        icon="heroicon-m-chevron-down"
                        color="gray"
                        dropdown-placement="top-end"
                    />
                </div>
            @endif
        </div>
    @endif

    {{-- Metadata strip: light, icon-led, exact datetimes on hover --}}
    @if ($view->updatedAt !== null || $view->createdAt !== null)
        <div
            class="flex flex-col gap-1 border-t border-gray-100 px-4 py-2.5 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400"
        >
            @if ($view->updatedAt !== null)
                <span
                    class="inline-flex items-center gap-1.5"
                    title="{{ DisplayDate::dateTime($view->updatedAt, weekday: true) }}"
                >
                    @svg(Heroicon::OutlinedPencil->getIconForSize(IconSize::Small), 'h-3.5 w-3.5 shrink-0', ['aria-hidden' => 'true'])
                    <span class="truncate">
                        @if ($view->editorName !== null)
                            {{ $view->editorName }} ·
                        @endif

                        {{ __('capell-admin::publish_panel.updated') }} {{ $view->updatedAt->diffForHumans() }}
                    </span>
                </span>
            @endif

            @if ($view->createdAt !== null)
                <span
                    class="inline-flex items-center gap-1.5"
                    title="{{ DisplayDate::dateTime($view->createdAt, weekday: true) }}"
                >
                    @svg(Heroicon::OutlinedPlus->getIconForSize(IconSize::Small), 'h-3.5 w-3.5 shrink-0', ['aria-hidden' => 'true'])
                    <span class="truncate">
                        {{ __('capell-admin::publish_panel.created') }} {{ $view->createdAt->diffForHumans() }}
                        @if ($view->creatorName !== null)
                            · {{ $view->creatorName }}
                        @endif
                    </span>
                </span>
            @endif
        </div>
    @endif

    @if ($this->showsVersionHistoryLink())
        {{-- Opening history only reads, so it stays usable while another editor holds the page's lock. --}}
        {{-- The drawer opens on the page editor, a round trip away: the link shows it is working until the drawer opens. --}}
        <div
            class="flex items-center gap-2 border-t border-gray-100 px-4 py-2.5 dark:border-white/10"
            data-capell-content-lock-exempt
            x-data="{ opening: false, timer: null }"
            x-on:x-modal-opened.document="opening = false; clearTimeout(timer)"
        >
            <x-filament::link
                tag="button"
                type="button"
                size="sm"
                icon="heroicon-m-clock"
                x-on:click="if (opening) return; opening = true; timer = setTimeout(() => opening = false, 15000); $wire.dispatch('open-version-history')"
                x-bind:disabled="opening"
                x-bind:aria-busy="opening"
                data-version-history-link
            >
                {{ __('capell-admin::event-sourcing.version_history') }}
            </x-filament::link>
            <span
                x-cloak
                x-show="opening"
                class="flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400"
                data-version-history-opening
            >
                <x-filament::loading-indicator class="h-4 w-4" />
                {{ __('capell-admin::event-sourcing.version_history_opening') }}
            </span>
        </div>
    @endif

    <x-filament-actions::modals />
</div>
