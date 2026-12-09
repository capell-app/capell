@props([
    /** @var list<\Capell\Admin\Data\Reports\ReportMetricData> $metrics */
    'metrics' => [],
    /** @var list<\Capell\Admin\Data\Reports\ReportFindingData> $findings */
    'findings' => [],
    'emptyState' => '',
    /** Replaces the "Findings" heading, and shows above the empty state too, when the report is a panel of its own. */
    'heading' => null,
    'description' => null,
])

@php
    $findingsHeading = $heading ?? __('capell-admin::reports.findings_heading');
    $severityRank = ['critical' => 0, 'warning' => 1, 'info' => 2];
    $findings = collect($findings)->sortBy(fn ($finding) => $severityRank[$finding->severity->value] ?? 3)->values()->all();
@endphp

@if ($metrics !== [] || $findings !== [])
    <div class="space-y-6">
        @if ($metrics !== [])
            <div
                class="grid gap-4 md:grid-cols-3"
                data-capell-report-tiles
            >
                @foreach ($metrics as $metric)
                    <x-filament::section
                        compact
                        :heading="$metric->label"
                    >
                        <div
                            class="text-2xl font-semibold text-gray-950 dark:text-white"
                        >
                            {{ $metric->value }}
                        </div>

                        @if ($metric->description !== null)
                            <div
                                class="mt-2 text-sm text-gray-600 dark:text-gray-300"
                            >
                                {{ $metric->description }}
                            </div>
                        @endif
                    </x-filament::section>
                @endforeach
            </div>
        @endif

        @if ($findings !== [])
            <div class="space-y-3">
                <h2
                    class="text-base font-semibold text-gray-950 dark:text-white"
                >
                    {{ $findingsHeading }}
                </h2>

                @if ($description !== null)
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ $description }}</p>
                @endif

                @foreach ($findings as $finding)
                    @php
                        $severityLabel = match ($finding->severity->value) {
                            'critical' => __('capell-admin::reports.finding_severity_critical'),
                            'warning' => __('capell-admin::reports.finding_severity_warning'),
                            default => __('capell-admin::reports.finding_severity_info'),
                        };
                        $severityColor = match ($finding->severity->value) {
                            'critical' => 'danger',
                            'warning' => 'warning',
                            default => 'info',
                        };
                    @endphp

                    <x-filament::section compact>
                        <div
                            class="flex flex-wrap items-start justify-between gap-3"
                        >
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-filament::badge :color="$severityColor">
                                        <span class="sr-only"
                                            >{{ __('capell-admin::generic.status') }}:</span
                                        >
                                        {{ $severityLabel }}
                                    </x-filament::badge>

                                    @if ($finding->recordLabel !== null)
                                        <span
                                            class="text-sm font-medium text-gray-500 dark:text-gray-400"
                                        >
                                            {{ $finding->recordLabel }}
                                        </span>
                                    @endif
                                </div>

                                <div
                                    class="mt-2 text-sm font-semibold text-gray-950 dark:text-white"
                                >
                                    {{ $finding->title }}
                                </div>

                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                                    {{ $finding->description }}
                                </p>

                                @if ($finding->remediation !== null)
                                    <p class="mt-2 text-sm font-medium text-gray-700 dark:text-gray-200">
                                        {{ $finding->remediation }}
                                    </p>
                                @endif

                                @if ($finding->evidence !== [])
                                    <dl
                                        class="mt-3 grid gap-1 text-xs text-gray-500 dark:text-gray-400"
                                    >
                                        @foreach (collect($finding->evidence)->reject(fn ($value, $key) => str_ends_with((string) $key, '_id')) as $key => $value)
                                            <div class="flex gap-2">
                                                <dt class="font-medium">
                                                    {{ str($key)->replace('_', ' ')->headline() }}:
                                                </dt>
                                                <dd>
                                                    {{ is_scalar($value) || $value === null ? (string) ($value ?? '—') : json_encode($value, JSON_UNESCAPED_SLASHES) }}
                                                </dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                @endif
                            </div>

                            @if ($finding->url !== null && $finding->actionLabel !== null)
                                <x-filament::link
                                    :href="$finding->url"
                                    class="shrink-0"
                                >
                                    {{ $finding->actionLabel }}
                                </x-filament::link>
                            @endif
                        </div>
                    </x-filament::section>
                @endforeach
            </div>
        @endif
    </div>
@elseif ($heading !== null)
    <div class="space-y-3">
        <h2 class="text-base font-semibold text-gray-950 dark:text-white">
            {{ $heading }}
        </h2>

        @if ($description !== null)
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $description }}</p>
        @endif

        <x-filament::section> {{ $emptyState }} </x-filament::section>
    </div>
@else
    <x-filament::section> {{ $emptyState }} </x-filament::section>
@endif
