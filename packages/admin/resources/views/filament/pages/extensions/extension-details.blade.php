@php
    use Carbon\CarbonInterface;

    $adminLinks = is_array($adminLinks ?? null) ? $adminLinks : [];
    $description = $record['description'] ?? null;
    $version = $record['version'] ?? null;
    $latestVersion = $record['latestVersion'] ?? null;
    $installed = ($record['installed'] ?? false) === true;
    $updateAvailable = ($record['updateAvailable'] ?? false) === true;
    $paid = in_array($record['tier'] ?? 'free', ['premium', 'paid', 'pro'], true);
    $runtimeStatus = $record['runtimeStatus'] ?? 'not_installed';
    $installedAt = $record['installedAt'] ?? null;
    $documentationUrl = $record['documentationUrl'] ?? null;
    $attentionReasons = array_values(array_filter(
        is_array($record['attentionReasons'] ?? null) ? $record['attentionReasons'] : [],
        fn (mixed $reason): bool => is_string($reason) && $reason !== '',
    ));

    [$statusLabel, $statusColor] = match (true) {
        ! $installed => [__('capell-admin::generic.extension_status_not_installed'), 'gray'],
        ($record['blocked'] ?? false) === true => [__('capell-admin::generic.extension_status_blocked'), 'danger'],
        ($record['needsAttention'] ?? false) === true => [__('capell-admin::generic.extension_status_needs_attention'), 'warning'],
        ($record['enabled'] ?? true) === false => [__('capell-admin::generic.extension_status_disabled'), 'gray'],
        default => [__('capell-admin::generic.extension_status_active'), 'success'],
    };

    $facts = array_filter([
        __('capell-admin::generic.extension_details_price') => $paid
            ? __('capell-admin::generic.extension_details_paid')
            : __('capell-admin::generic.extension_details_free'),
        __('capell-admin::generic.extension_details_version') => $installed ? $version : null,
        __('capell-admin::generic.extension_details_installed_on') => $installedAt instanceof CarbonInterface
            ? \Capell\Core\Support\Dates\DisplayDate::date($installedAt)
            : null,
        __('capell-admin::generic.extension_details_latest') => $updateAvailable && is_string($latestVersion) && $latestVersion !== ''
            ? $latestVersion
            : ($installed ? __('capell-admin::generic.extension_details_up_to_date') : $latestVersion),
    ], fn (mixed $value): bool => is_string($value) && $value !== '');
@endphp

<div
    class="space-y-6"
    data-extension-details
>
    @if (is_string($description) && $description !== '')
        <p class="text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $description }}</p>
    @endif

    <section
        class="space-y-2"
        data-extension-details-status
    >
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
            {{ __('capell-admin::generic.extension_details_status') }}
        </h3>
        <x-filament::badge
            :color="$statusColor"
            class="w-fit"
        >
            {{ $statusLabel }}
        </x-filament::badge>
        @foreach ($attentionReasons as $attentionReason)
            <p class="text-warning-800 dark:text-warning-200 flex gap-1.5 text-sm">
                @svg('heroicon-m-exclamation-triangle', 'mt-0.5 size-4 shrink-0')
                <span>{{ $attentionReason }}</span>
            </p>
        @endforeach
    </section>

    @if ($installed)
        <section
            class="space-y-2"
            data-extension-details-links
        >
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                {{ __('capell-admin::generic.extension_details_adds') }}
            </h3>
            @if ($adminLinks === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('capell-admin::generic.extension_details_adds_none') }}
                </p>
            @else
                <ul
                    class="divide-y divide-gray-200 rounded-lg border border-gray-200 dark:divide-white/10 dark:border-white/10"
                >
                    @foreach ($adminLinks as $adminLink)
                        <li class="px-3 py-2">
                            <x-filament::link
                                :href="$adminLink['url']"
                                size="sm"
                                data-extension-admin-link
                            >
                                {{ $adminLink['label'] }}
                            </x-filament::link>
                            @if (is_string($adminLink['description'] ?? null))
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $adminLink['description'] }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    <dl
        class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm"
        data-extension-details-facts
    >
        @foreach ($facts as $factLabel => $factValue)
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">
                    {{ $factLabel }}
                </dt>
                <dd class="font-medium text-gray-950 dark:text-white">
                    {{ $factValue }}
                </dd>
            </div>
        @endforeach
    </dl>

    @if (($record['runtimeAllowed'] ?? true) === false)
        @php
            $runtimeExplanation = match ($record['runtimeGateReason'] ?? $runtimeStatus) {
                'domain_mismatch' => __('capell-admin::generic.extension_runtime_gate_domain_mismatch'),
                'expired', 'expired_without_activation' => __('capell-admin::generic.extension_runtime_gate_expired'),
                'unverified' => __('capell-admin::generic.extension_runtime_gate_unverified'),
                'unapproved' => __('capell-admin::generic.extension_runtime_gate_unapproved'),
                'invalid' => __('capell-admin::generic.extension_runtime_gate_invalid'),
                'revoked' => __('capell-admin::generic.extension_runtime_gate_revoked'),
                'provider_quarantined' => __('capell-admin::generic.extension_runtime_gate_provider_quarantined'),
                'composer_missing', 'composer_unavailable', 'missing_registry_manifest', 'version_mismatch' => __('capell-admin::generic.extension_runtime_gate_composer_drift'),
                'marketplace_runtime_disallowed' => __('capell-admin::generic.extension_runtime_gate_disallowed'),
                'missing_marketplace_activation' => __('capell-admin::generic.extension_runtime_gate_missing'),
                default => __('capell-admin::generic.extension_runtime_gate_unknown'),
            };
        @endphp
        <p class="text-sm">{{ $runtimeExplanation }}</p>
    @endif

    @if ($runtimeStatus === 'disabled')
        <p class="text-sm">{{ __('capell-admin::generic.extension_lifecycle_disabled_action') }}</p>
    @elseif ($runtimeStatus === 'failed')
        <p class="text-sm">{{ __('capell-admin::generic.extension_lifecycle_failed_action') }}</p>
    @endif

    @if (! empty($record['healthAlerts']))
        <section
            aria-label="{{ __('capell-admin::generic.extension_health_alerts') }}"
            class="space-y-3"
        >
            <h3 class="text-sm font-semibold">
                {{ __('capell-admin::generic.extension_health_alerts') }}
            </h3>
            @foreach ($record['healthAlerts'] as $alert)
                <article
                    class="rounded-lg border border-gray-200 p-3 dark:border-white/10"
                >
                    <h4 class="font-semibold">{{ $alert['title'] }}</h4>
                    <p class="mt-1 text-sm">{{ $alert['message'] }}</p>
                    @if (is_string($alert['requiredAction'] ?? null) && trim($alert['requiredAction']) !== '')
                        <p class="mt-2 text-sm"><span class="font-semibold">{{ __('capell-admin::generic.extension_health_alert_required_action') }}:</span> {{ $alert['requiredAction'] }}</p>
                    @endif
                    @if (is_string($alert['developerDetail'] ?? null) && trim($alert['developerDetail']) !== '' && \Capell\Admin\Filament\Pages\ExtensionsPage::canManageExtensions())
                        <details class="mt-2 text-sm">
                            <summary
                                class="text-primary-600 dark:text-primary-400 cursor-pointer underline"
                            >
                                {{ __('capell-admin::dashboard.extension_developer_detail') }}
                            </summary>
                            <p class="mt-1 text-gray-600 dark:text-gray-300">{{ $alert['developerDetail'] }}</p>
                        </details>
                    @endif
                </article>
            @endforeach
        </section>
    @endif

    @if (is_string($documentationUrl) && $documentationUrl !== '')
        <div>
            <a
                href="{{ $documentationUrl }}"
                target="_blank"
                rel="noopener noreferrer"
                class="text-primary-600 hover:text-primary-700 dark:text-primary-400 dark:hover:text-primary-300 inline-flex items-center gap-1.5 text-sm font-medium"
            >
                <x-filament::icon
                    icon="heroicon-m-book-open"
                    class="h-4 w-4"
                />
                {{ __('capell-admin::generic.documentation') }}
            </a>
        </div>
    @endif
</div>
