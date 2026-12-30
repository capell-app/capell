<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics;

use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Capell\Core\Actions\HostMonitor\BuildDeferrableTasksStatusAction;
use Capell\Core\Actions\HostMonitor\BuildServerSettingsRecommendationsAction;
use Capell\Core\Contracts\Health\ServerSettingsReader;
use Capell\Core\Data\Diagnostics\ServerSettingRecommendationData;
use Capell\Core\Enums\Diagnostics\ServerSettingFlag;
use Illuminate\Support\Number;
use Override;
use Throwable;

/** Adds a "Recommended settings" section to Site Health: measured values against the host's cores and RAM, with the change to make. */
final readonly class ServerSettingsSiteHealthReportExtender implements SiteHealthReportExtender
{
    public function __construct(private ServerSettingsReader $reader) {}

    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sections(): array
    {
        try {
            $settings = $this->reader->read();
            $result = BuildServerSettingsRecommendationsAction::run($settings);
        } catch (Throwable $throwable) {
            report($throwable);

            return [];
        }

        $checks = array_map($this->check(...), $result->recommendations);

        foreach ($result->unmeasured as $setting) {
            // No opcache figures on a live site most often means opcache is off, which the owner can mend. Elsewhere it is a note.
            $opcacheOnLiveSite = $setting === 'opcache' && $settings->production;

            $checks[] = new DiagnosticCheckData(
                status: $opcacheOnLiveSite ? 'amber' : DiagnosticCheckData::NOT_MEASURED,
                label: $setting,
                detail: (string) __('capell-admin::server-settings.not_measured', ['setting' => $setting]),
                remediation: $opcacheOnLiveSite ? (string) __('capell-admin::server-settings.change_opcache_off') : null,
            );
        }

        if ($result->recommendations === [] && $result->anyMeasured) {
            array_unshift($checks, new DiagnosticCheckData(
                status: 'green',
                label: (string) __('capell-admin::server-settings.healthy_label'),
                detail: (string) __('capell-admin::server-settings.healthy'),
            ));
        }

        $checks[] = $this->uploads();
        $checks[] = $this->deferrableTasks();

        return [new DiagnosticSectionData((string) __('capell-admin::server-settings.section'), $checks)];
    }

    /** The upload window tells an editor to ask their developer, who finds the settings here. Pictures and links work as it is, so it is a tip. */
    private function uploads(): DiagnosticCheckData
    {
        $settings = LibraryUploadRule::settingsBelowFilms();
        $label = (string) __('capell-admin::server-settings.uploads_label');
        $limit = ['limit' => LibraryUploadRule::maximumSize()];

        if ($settings === []) {
            return new DiagnosticCheckData(status: 'green', label: $label, detail: (string) __('capell-admin::server-settings.uploads_room', $limit));
        }

        $names = array_map(
            static fn (string $setting, int $kilobytes): string => (string) __('capell-admin::server-settings.uploads_setting', ['setting' => $setting, 'limit' => Number::fileSize($kilobytes * 1024, maxPrecision: 1)]),
            array_keys($settings),
            $settings,
        );

        return new DiagnosticCheckData(
            status: DiagnosticCheckData::NOTE,
            label: $label,
            detail: (string) __('capell-admin::server-settings.uploads_small', $limit),
            remediation: (string) __('capell-admin::server-settings.uploads_change', ['settings' => implode(', ', $names)]),
        );
    }

    private function deferrableTasks(): DiagnosticCheckData
    {
        $status = BuildDeferrableTasksStatusAction::run();
        $label = (string) __('capell-admin::server-settings.deferrable_label');

        if (! $status->enabled()) {
            return new DiagnosticCheckData(status: 'green', label: $label, detail: (string) __('capell-admin::server-settings.deferrable_off'));
        }

        $detail = (string) __('capell-admin::server-settings.deferrable_listed', ['tasks' => implode(', ', $status->tasks)]);
        $detail .= ' ' . ($status->deferred === []
            ? (string) __('capell-admin::server-settings.deferrable_none_deferred')
            : (string) __('capell-admin::server-settings.deferrable_deferred', ['tasks' => implode(', ', $status->deferred)]));

        return new DiagnosticCheckData(status: $status->deferred === [] ? 'green' : 'amber', label: $label, detail: $detail);
    }

    private function check(ServerSettingRecommendationData $recommendation): DiagnosticCheckData
    {
        $values = [
            'measured' => $recommendation->measured,
            'recommended' => $recommendation->recommended,
        ];

        return new DiagnosticCheckData(
            status: match ($recommendation->flag) {
                // Tips: PHP does a little more work or keeps a worker too many. The others mean the server runs out of room.
                ServerSettingFlag::ValidateTimestamps, ServerSettingFlag::OpcacheInternedStrings, ServerSettingFlag::IdleQueueWorkers => DiagnosticCheckData::NOTE,
                default => 'amber',
            },
            label: $recommendation->setting,
            detail: (string) __('capell-admin::server-settings.measured_detail', $values),
            remediation: match ($recommendation->flag) {
                ServerSettingFlag::ValidateTimestamps => (string) __('capell-admin::server-settings.change_validate_timestamps', $values),
                ServerSettingFlag::OpcacheMemory => (string) __('capell-admin::server-settings.change_opcache_memory', $values),
                ServerSettingFlag::OpcacheInternedStrings => (string) __('capell-admin::server-settings.change_opcache_interned_strings', $values),
                ServerSettingFlag::OpcacheMaxFiles => (string) __('capell-admin::server-settings.change_opcache_max_files', $values),
                ServerSettingFlag::FpmMaxChildren => (string) __('capell-admin::server-settings.change_fpm_max_children', $values),
                ServerSettingFlag::SwapPressure => (string) __('capell-admin::server-settings.change_swap_pressure', $values),
                ServerSettingFlag::IdleQueueWorkers => (string) __('capell-admin::server-settings.change_idle_queue_workers', $values),
            },
        );
    }
}
