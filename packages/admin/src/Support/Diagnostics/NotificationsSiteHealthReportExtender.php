<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics;

use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Data\Notifications\NotificationChannelData;
use Capell\Admin\Filament\Pages\NotificationSettingsPage;
use Capell\Admin\Models\AdminNotificationChannel;
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Support\Permissions\SiteAccess;
use Override;

/** Adds a "Notifications" section to Site health: every channel whose last message did not get through. */
final readonly class NotificationsSiteHealthReportExtender implements SiteHealthReportExtender
{
    public function __construct(private NotificationChannelRegistry $channels) {}

    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sections(): array
    {
        // Channels belong to the whole installation, so they are for somebody who looks after every site.
        if (! SiteAccess::current()->isGlobal() || ! resolve(RuntimeSchemaState::class)->hasTable((new AdminNotificationChannel)->getTable())) {
            return [];
        }

        $failed = AdminNotificationChannel::query()->whereNotNull('last_failed_at')->get()->keyBy('channel');
        $checks = [];

        foreach ($this->channels->all() as $channel) {
            $row = $failed->get($channel->key);

            if ($row instanceof AdminNotificationChannel) {
                $checks[] = $this->failure($channel, $row);
            }
        }

        return [new DiagnosticSectionData((string) __('capell-admin::notification_settings.health_section'), $checks === [] ? [new DiagnosticCheckData(
            status: 'green',
            label: (string) __('capell-admin::notification_settings.health_label'),
            detail: (string) __('capell-admin::notification_settings.health_fine'),
        )] : $checks)];
    }

    private function failure(NotificationChannelData $channel, AdminNotificationChannel $row): DiagnosticCheckData
    {
        return new DiagnosticCheckData(
            status: 'amber',
            label: $channel->label(),
            detail: (string) __('capell-admin::notification_settings.health_failed', [
                'channel' => $channel->label(),
                'date' => DisplayDate::dateTime($row->last_failed_at),
            ]),
            remediation: (string) __('capell-admin::notification_settings.health_remedy'),
            fixUrl: NotificationSettingsPage::canAccess() ? NotificationSettingsPage::getUrl() : null,
        );
    }
}
