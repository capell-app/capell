<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Notifications;

use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\SlackMessage;

final class EnquiryNotification extends Notification implements ShouldQueue
{
    use ChoosesNotificationChannels;
    use Queueable;

    public function notificationGroup(): string
    {
        return 'enquiries';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('A new enquiry')->line('Somebody wrote.');
    }

    /** @return array<string, string> */
    public function toDatabase(object $notifiable): array
    {
        return ['title' => 'A new enquiry', 'format' => 'filament'];
    }

    public function toSlack(object $notifiable): SlackMessage
    {
        return (new SlackMessage)->text('A new enquiry');
    }

    /** @return array<string, string> */
    public function toPager(object $notifiable): array
    {
        return ['text' => 'A new enquiry'];
    }
}
