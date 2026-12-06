@php
    /** @var array<string, mixed> $selection */
    /** @var \Capell\Marketplace\Data\MarketplaceEnvironmentReadinessData $readiness */
    use Capell\Marketplace\Enums\MarketplaceInstallCapability;

    $dependencyCount = count($selection['dependency_records']);
    $canInstallAutomatically = $readiness->canInstallAutomatically();

    // A healthy host has nothing to warn about here, and a summary that always
    // speaks turns into noise directly above the confirmation.
    $showReadinessSummary = true;
@endphp

<div
    class="space-y-5"
    x-init="$nextTick(() => $el.querySelector('[data-capell-marketplace-review-heading]')?.focus())"
>
    <div
        class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
    >
        <div class="space-y-1">
            <h3
                tabindex="-1"
                data-capell-marketplace-review-heading
                class="text-base font-semibold text-gray-950 outline-none dark:text-white"
            >
                {{ __('capell-marketplace::marketplace.selection.review_heading') }}
            </h3>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{
                    trans_choice('capell-marketplace::marketplace.selection.review_summary', $selection['selected_count'], [
                        'count' => $selection['selected_count'],
                    ])
                }}
            </p>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __('capell-marketplace::marketplace.selection.review_description') }}
            </p>
        </div>
    </div>

    <div
        class="rounded-lg bg-blue-50 px-4 py-3 text-sm text-blue-800 ring-1 ring-blue-600/20 dark:bg-blue-500/10 dark:text-blue-200 dark:ring-blue-500/30"
    >
        {{ __('capell-marketplace::marketplace.selection.review_not_started_notice') }}
    </div>

    @if ($selection['has_premium_records'])
        <div
            class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/30"
        >
            {{ __('capell-marketplace::marketplace.selection.premium_notice') }}
        </div>
    @endif

    @if ($selection['missing_dependencies'] !== [] || $selection['blocked_dependencies'] !== [])
        <div
            class="space-y-2 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-700 ring-1 ring-red-600/20 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/30"
        >
            @if ($selection['missing_dependencies'] !== [])
                <p>
                    {{ __('capell-marketplace::marketplace.selection.missing_dependencies', ['dependencies' => implode(', ', $selection['missing_dependencies'])]) }}
                </p>
            @endif

            @foreach ($selection['blocked_dependencies'] as $dependency)
                <p>
                    {{
                        __('capell-marketplace::marketplace.selection.blocked_dependency', [
                            'name' => $dependency['name'],
                            'reason' => $dependency['reason'] ?? __('capell-marketplace::marketplace.selection.blocked.unavailable'),
                        ])
                    }}
                </p>
            @endforeach
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_24rem]">
        <div
            class="overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900"
        >
            <div
                class="border-b border-gray-200 px-4 py-3 dark:border-white/10"
            >
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                    {{ __('capell-marketplace::marketplace.selection.selected_extensions_heading') }}
                </h4>
            </div>

            <div class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($selection['explicit_records'] as $record)
                    @php
                        $composerName = is_string($record['composer_name'] ?? null) ? $record['composer_name'] : '';
                        $isPremium = in_array($record, $selection['premium_records'], true);
                    @endphp

                    <div
                        class="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="truncate text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ $record['name'] ?? $composerName }}
                                </p>

                                @if ($isPremium)
                                    <span
                                        class="rounded-md bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300"
                                    >
                                        {{ __('capell-marketplace::marketplace.selection.premium_badge') }}
                                    </span>
                                @endif

                                @if (is_string($record['maturity_label'] ?? null) && $record['maturity_label'] !== '')
                                    <span
                                        @class([
                                        'rounded-md px-2 py-0.5 text-xs font-medium ring-1',
                                        'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300' => ($record['maturity'] ?? null) === 'beta',
                                        'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-300' => ($record['maturity'] ?? null) !== 'beta',
                                    ])
                                    >
                                        {{ $record['maturity_label'] }}
                                    </span>
                                @endif
                            </div>

                            @if ($composerName !== '')
                                <p class="truncate text-xs text-gray-500 dark:text-gray-400">{{ $composerName }}</p>
                            @endif

                            @if (is_array($record['install_confirmation'] ?? null) && is_string($record['install_confirmation']['summary'] ?? null))
                                <p class="text-sm text-gray-600 dark:text-gray-400">
                                    {{ $record['install_confirmation']['summary'] }}
                                </p>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <div
            class="rounded-lg border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900"
        >
            <div class="space-y-1">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                    {{ __('capell-marketplace::marketplace.selection.dependencies_heading') }}
                </h4>
                @if ($dependencyCount > 0)
                    <p class="text-sm font-medium text-sky-700 dark:text-sky-300">
                        {{ trans_choice('capell-marketplace::marketplace.selection.dependency_count', $dependencyCount, ['count' => $dependencyCount]) }}
                    </p>
                @endif

                <p class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('capell-marketplace::marketplace.selection.dependencies_description') }}
                </p>
            </div>

            <div class="mt-4 space-y-3">
                @forelse ($selection['dependency_records'] as $record)
                    @php
                        $composerName = is_string($record['composer_name'] ?? null) ? $record['composer_name'] : '';
                        $isPremium = in_array($record, $selection['premium_records'], true);
                    @endphp

                    <div
                        class="rounded-lg bg-sky-50 px-3 py-3 text-sm ring-1 ring-sky-600/20 dark:bg-sky-500/10 dark:ring-sky-500/30"
                    >
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="truncate text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ $record['name'] ?? $composerName }}
                                </p>

                                <span
                                    class="rounded-md bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-700 ring-1 ring-sky-600/20 dark:bg-sky-500/15 dark:text-sky-200"
                                >
                                    {{ __('capell-marketplace::marketplace.selection.dependency_badge') }}
                                </span>

                                @if ($isPremium)
                                    <span
                                        class="rounded-md bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300"
                                    >
                                        {{ __('capell-marketplace::marketplace.selection.premium_badge') }}
                                    </span>
                                @endif

                                @if (is_string($record['maturity_label'] ?? null) && $record['maturity_label'] !== '')
                                    <span
                                        @class([
                                        'rounded-md px-2 py-0.5 text-xs font-medium ring-1',
                                        'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300' => ($record['maturity'] ?? null) === 'beta',
                                        'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-300' => ($record['maturity'] ?? null) !== 'beta',
                                    ])
                                    >
                                        {{ $record['maturity_label'] }}
                                    </span>
                                @endif
                            </div>

                            @if ($composerName !== '')
                                <p class="truncate text-xs text-gray-500 dark:text-gray-400">{{ $composerName }}</p>
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        {{ __('capell-marketplace::marketplace.selection.dependencies_empty') }}
                    </p>
                @endforelse
            </div>
        </div>
    </div>

    <div
        class="space-y-3 rounded-lg border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900"
    >
        <div class="space-y-1">
            <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                {{ __('capell-marketplace::marketplace.selection.complete_impact_heading') }}
            </h4>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __('capell-marketplace::marketplace.selection.complete_impact_description') }}
            </p>
        </div>

        <div class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($selection['impact_records'] as $impact)
                @php
                    $operations = collect(['migrations', 'routes', 'scheduled_jobs', 'storage', 'permissions'])
                        ->flatMap(fn (string $key): array => $impact[$key] ?? [])
                        ->values();
                @endphp

                <div class="space-y-2 py-3 first:pt-0 last:pb-0">
                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <span
                            class="font-semibold text-gray-950 dark:text-white"
                        >
                            {{ $impact['name'] }}
                        </span>
                        <span class="text-gray-500 dark:text-gray-400">
                            {{ $impact['reason'] }}
                        </span>
                    </div>
                    <dl
                        class="grid gap-2 text-xs text-gray-600 sm:grid-cols-3 dark:text-gray-300"
                    >
                        <div>
                            <dt class="font-medium">
                                {{ __('capell-marketplace::marketplace.selection.impact_maturity') }}
                            </dt>
                            <dd>
                                {{ __('capell-marketplace::marketplace.selection.impact_values.maturity.' . $impact['maturity']) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="font-medium">
                                {{ __('capell-marketplace::marketplace.selection.impact_entitlement') }}
                            </dt>
                            <dd>
                                {{ __('capell-marketplace::marketplace.selection.impact_values.entitlement.' . $impact['entitlement']) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="font-medium">
                                {{ __('capell-marketplace::marketplace.selection.impact_package_change') }}
                            </dt>
                            <dd>
                                {{ __('capell-marketplace::marketplace.selection.impact_values.operation.' . $impact['operation']) }} {{ $impact['target_version'] }}
                            </dd>
                        </div>
                    </dl>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        {{ $operations->isEmpty() ? __('capell-marketplace::marketplace.selection.impact_none') : $operations->implode(', ') }}
                    </p>
                </div>
            @endforeach
        </div>
    </div>

    @php
        $installOptions = collect($selection['install_records'])
            ->flatMap(fn (array $record): array => is_array($record['install_options'] ?? null) ? $record['install_options'] : [])
            ->filter(fn (mixed $option): bool => is_array($option) && is_string($option['key'] ?? null) && $option['key'] !== '')
            ->unique('key')
            ->values();
    @endphp

    @if ($installOptions->isNotEmpty())
        <div
            class="space-y-3 rounded-lg border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900"
        >
            <div class="space-y-1">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                    {{ __('capell-marketplace::marketplace.selection.install_options_heading') }}
                </h4>
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('capell-marketplace::marketplace.selection.install_options_description') }}
                </p>
            </div>

            <div class="space-y-3">
                @foreach ($installOptions as $option)
                    @php
                        $optionKey = $option['key'];
                        $optionType = is_string($option['type'] ?? null) ? $option['type'] : 'checkbox';
                        $optionLabel = is_string($option['label'] ?? null) ? $option['label'] : $optionKey;
                        $optionHelp = is_string($option['help'] ?? null) ? $option['help'] : null;
                    @endphp

                    @if (in_array($optionType, ['checkbox', 'toggle', 'boolean'], true))
                        <label class="flex items-start gap-3 text-sm">
                            <x-filament::input.checkbox
                                wire:model="selectedMarketplaceInstallOptions.{{ $optionKey }}"
                            />

                            <span class="space-y-1">
                                <span
                                    class="block font-medium text-gray-900 dark:text-white"
                                >
                                    {{ $optionLabel }}
                                </span>

                                @if ($optionHelp !== null)
                                    <span
                                        class="block text-gray-600 dark:text-gray-400"
                                    >
                                        {{ $optionHelp }}
                                    </span>
                                @endif
                            </span>
                        </label>
                    @else
                        <label class="block space-y-1 text-sm">
                            <span
                                class="font-medium text-gray-900 dark:text-white"
                            >
                                {{ $optionLabel }}
                            </span>
                            <x-filament::input.wrapper>
                                <x-filament::input
                                    type="text"
                                    wire:model="selectedMarketplaceInstallOptions.{{ $optionKey }}"
                                />
                            </x-filament::input.wrapper>

                            @if ($optionHelp !== null)
                                <span
                                    class="block text-gray-600 dark:text-gray-400"
                                >
                                    {{ $optionHelp }}
                                </span>
                            @endif
                        </label>
                    @endif
                @endforeach
            </div>
        </div>
    @endif

    @if ($this->marketplaceSelectionRequiresLicenceKey($selection))
        <label
            class="block space-y-1 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-500/40 dark:bg-amber-500/10"
            data-capell-marketplace-licence-form
        >
            <span
                class="block font-semibold text-amber-950 dark:text-amber-100"
            >
                {{ __('capell-marketplace::marketplace.install.license_key_label') }}
            </span>
            <x-filament::input.wrapper
                :valid="! $errors->has('marketplaceLicenseKey')"
            >
                <x-filament::input
                    type="password"
                    wire:model="marketplaceLicenseKey"
                    autocomplete="off"
                    data-capell-marketplace-licence-key
                />
            </x-filament::input.wrapper>
            <span class="block text-amber-800 dark:text-amber-200">
                {{ __('capell-marketplace::marketplace.install.license_key_help') }}
            </span>
            @error('marketplaceLicenseKey')
                <span
                    class="block text-danger-600"
                    data-capell-marketplace-licence-error
                    >{{ $message }}</span
                >
            @enderror
        </label>
    @endif

    {{-- Only asked when a theme is actually being installed, and off by default:
         applying a theme changes what every visitor sees. --}}
    @if ($this->marketplaceSelectionContainsTheme())
        <label
            data-capell-marketplace-activate-theme-option
            class="flex items-start gap-3 rounded-lg border border-gray-200 bg-white p-4 text-sm dark:border-white/10 dark:bg-gray-900"
        >
            <x-filament::input.checkbox
                wire:model.live="activateMarketplaceThemesAfterInstall"
            />

            <span class="space-y-1">
                <span class="block font-semibold text-gray-950 dark:text-white">
                    {{ __('capell-marketplace::marketplace.selection.activate_theme_after_install_label') }}
                </span>
                <span class="block text-gray-600 dark:text-gray-400">
                    {{ __('capell-marketplace::marketplace.selection.activate_theme_after_install_help') }}
                </span>
            </span>
        </label>
    @endif

    @if ($selection['contains_beta'])
        <label
            class="flex items-start gap-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-500/40 dark:bg-amber-500/10"
        >
            <x-filament::input.checkbox
                wire:model.live="betaMarketplaceExtensionsAcknowledged"
            />

            <span class="space-y-1">
                <span
                    class="block font-semibold text-amber-950 dark:text-amber-100"
                >
                    {{ __('capell-marketplace::marketplace.selection.beta_acknowledgement_label') }}
                </span>
                <span class="block text-amber-800 dark:text-amber-200">
                    {{ __('capell-marketplace::marketplace.selection.beta_acknowledgement_help') }}
                </span>
                @if ($selection['beta_dependency_composer_names'] !== [])
                    <span class="block text-amber-800 dark:text-amber-200">
                        {{
                            __('capell-marketplace::marketplace.selection.beta_dependency_acknowledgement_help', [
                                'dependencies' => implode(', ', $selection['beta_dependency_composer_names']),
                            ])
                        }}
                    </span>
                @endif
            </span>
        </label>
    @endif

    {{-- The host's capability belongs before the confirmation, not after it. --}}
    @if ($showReadinessSummary)
        <div
            data-capell-marketplace-readiness-summary
            data-capell-marketplace-readiness-capability="{{ $readiness->capability->value }}"
            class="space-y-2 rounded-lg border border-gray-200 bg-white p-4 text-sm dark:border-white/10 dark:bg-gray-900"
        >
            <h4 class="text-sm font-semibold text-gray-950 dark:text-white">
                {{ __('capell-marketplace::marketplace.readiness.summary_heading') }}
            </h4>

            <p class="text-gray-600 dark:text-gray-400">
                {{ $readiness->capability->getLabel() }} — {{ __('capell-marketplace::marketplace.readiness.banner.' . $readiness->capability->value) }}
            </p>

            <p class="text-gray-600 dark:text-gray-400">
                {{ __('capell-marketplace::marketplace.install.default_confirmation') }}
            </p>

            @foreach ([...$readiness->failedChecks(), ...$readiness->warnedChecks()] as $readinessCheck)
                <p
                    data-capell-marketplace-readiness-check="{{ $readinessCheck->key }}"
                    class="text-gray-600 dark:text-gray-400"
                >
                    {{ $readinessCheck->message }}

                    @if ($readinessCheck->remediation !== null)
                        {{ $readinessCheck->remediation }}
                    @endif
                </p>
            @endforeach
        </div>
    @endif

    @if ($canInstallAutomatically)
        <label
            class="flex items-start gap-3 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm dark:border-blue-500/30 dark:bg-blue-500/10"
        >
            <x-filament::input.checkbox
                wire:model.live="installReviewedMarketplaceExtensionsConfirmed"
            />

            <span class="space-y-1">
                <span
                    class="block font-semibold text-blue-950 dark:text-blue-100"
                >
                    {{ __('capell-marketplace::marketplace.selection.confirm_download_install_label') }}
                </span>
                <span class="block text-blue-800 dark:text-blue-200">
                    {{ __('capell-marketplace::marketplace.selection.confirm_download_install_help') }}
                </span>
            </span>
        </label>
    @else
        {{-- The confirmation is withheld rather than disabled: on this host the
             install is something the operator runs, so the instructions are the
             call to action. --}}
        <div
            data-capell-marketplace-manual-install-cta
            data-capell-marketplace-readiness-capability="{{ $readiness->capability->value }}"
            class="space-y-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-500/40 dark:bg-amber-500/10"
        >
            <p class="font-semibold text-amber-950 dark:text-amber-100">
                {{ __('capell-marketplace::marketplace.readiness.manual_install_cta_heading') }}
            </p>

            <p class="text-amber-800 dark:text-amber-200">
                {{ __('capell-marketplace::marketplace.readiness.manual_install_cta_body') }}
            </p>

            <div class="flex flex-wrap gap-2">
                @foreach ($selection['explicit_records'] as $record)
                    @php
                        $recordSlug = is_string($record['slug'] ?? null) ? $record['slug'] : '';
                        $instructionsUrl = $this->manualInstallInstructionsUrl($recordSlug);
                    @endphp

                    @if ($instructionsUrl !== null)
                        <a
                            href="{{ $instructionsUrl }}"
                            data-capell-marketplace-manual-install-link="{{ $recordSlug }}"
                            class="inline-flex items-center justify-center rounded-lg bg-amber-600 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-amber-500"
                        >
                            {{
                                __('capell-marketplace::marketplace.readiness.manual_install_cta_action', [
                                    'name' => $record['name'] ?? $recordSlug,
                                ])
                            }}
                        </a>
                    @endif
                @endforeach
            </div>
        </div>
    @endif

    <template x-teleport="#capell-marketplace-browser-modal-footer">
        <div
            class="relative z-50 flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
        >
            <button
                type="button"
                wire:click="backToMarketplaceTable"
                class="inline-flex items-center justify-center rounded-lg px-4 py-2.5 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/10"
            >
                {{ __('capell-marketplace::marketplace.selection.back_to_table') }}
            </button>

            {{-- On a manual-only host the instructions above are the call to action, so there is no install button to disable. --}}
            @if ($canInstallAutomatically)
                @php
                    $installBlocker = match (true) {
                        ! $selection['can_install'] => __('capell-marketplace::marketplace.selection.install_blocked_selection'),
                        $selection['contains_beta'] && ! $this->betaMarketplaceExtensionsAcknowledged => __('capell-marketplace::marketplace.selection.install_blocked_beta'),
                        ! $this->installReviewedMarketplaceExtensionsConfirmed => __('capell-marketplace::marketplace.selection.install_blocked_confirm'),
                        default => null,
                    };
                @endphp

                <div
                    class="flex flex-col items-stretch gap-2 sm:flex-row sm:items-center"
                >
                    @if ($installBlocker !== null)
                        <p
                            data-capell-marketplace-install-blocker
                            class="text-sm text-gray-500 dark:text-gray-400"
                        >
                            {{ $installBlocker }}
                        </p>
                    @endif

                    <button
                        type="button"
                        wire:click="installReviewedMarketplaceExtensions"
                        wire:loading.attr="disabled"
                        wire:target="installReviewedMarketplaceExtensions"
                        @disabled($installBlocker !== null)
                        @class([
                        'inline-flex items-center justify-center rounded-lg px-4 py-2.5 text-sm font-semibold transition',
                        'bg-blue-600 text-white hover:bg-blue-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600 dark:bg-blue-500 dark:hover:bg-blue-400' => $installBlocker === null,
                        'cursor-not-allowed bg-gray-100 text-gray-400 dark:bg-white/10 dark:text-gray-500' => $installBlocker !== null,
                    ])
                    >
                        <span
                            wire:loading.remove
                            wire:target="installReviewedMarketplaceExtensions"
                        >
                            {{ trans_choice('capell-marketplace::marketplace.selection.final_install_count_button', $selection['install_count'], ['count' => $selection['install_count']]) }}
                        </span>

                        <span
                            wire:loading.flex
                            wire:target="installReviewedMarketplaceExtensions"
                            class="hidden items-center gap-2"
                        >
                            <x-filament::loading-indicator class="h-4 w-4" />
                            {{ __('capell-marketplace::marketplace.selection.installing_button') }}
                        </span>
                    </button>
                </div>
            @endif
        </div>
    </template>
</div>
