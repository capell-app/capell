<?php

declare(strict_types=1);

namespace Capell\Marketplace\Notifications;

use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Capell\Marketplace\Filament\Pages\MarketplacePackageOperationsPage;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\SlackMessage;

final class MarketplaceInstallOperationFailedNotification extends Notification implements ShouldQueue
{
    use ChoosesNotificationChannels;
    use Queueable;

    public function __construct(
        private readonly MarketplaceInstallAttempt $attempt,
        private readonly string $reason,
    ) {}

    public function notificationGroup(): AdminNotificationGroupEnum
    {
        return AdminNotificationGroupEnum::PackageOperations;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) __('capell-marketplace::marketplace.operations.notification_subject', [
                'package' => $this->attempt->composer_name,
            ]))
            ->line((string) __('capell-marketplace::marketplace.operations.notification_intro', [
                'package' => $this->attempt->composer_name,
                'status' => $this->attempt->status->value,
            ]))
            ->line($this->reason)
            ->action((string) __('capell-marketplace::marketplace.install.check_operation'), $this->operationUrl())
            ->line((string) __('capell-marketplace::marketplace.operations.notification_footer'));
    }

    /** Everybody in the Slack channel reads this, so the reason stays in the admin. */
    public function toSlack(object $notifiable): SlackMessage
    {
        return (new SlackMessage)->text(implode("\n", [
            (string) __('capell-marketplace::marketplace.operations.notification_subject', ['package' => $this->attempt->composer_name]),
            $this->operationUrl(),
        ]));
    }

    private function operationUrl(): string
    {
        return MarketplacePackageOperationsPage::getUrl([
            'operation' => $this->attempt->getKey(),
            'tab' => 'failed',
        ]);
    }
}
