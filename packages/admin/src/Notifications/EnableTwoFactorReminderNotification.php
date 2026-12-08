<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Asks one person to turn on two-factor sign-in, on behalf of an administrator. */
final class EnableTwoFactorReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(
        private readonly string $requesterName,
        private readonly string $siteName,
        private readonly string $url,
        /** False when the panel has no profile page: the link then only signs the person in. */
        private readonly bool $linksToProfile,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) __('capell-admin::users_list.two_factor_reminder.mail.subject', ['site' => $this->siteName]))
            ->greeting((string) __('capell-admin::users_list.two_factor_reminder.mail.greeting'))
            ->line((string) __('capell-admin::users_list.two_factor_reminder.mail.intro', [
                'requester' => $this->requesterName,
                'site' => $this->siteName,
            ]))
            ->line((string) __('capell-admin::users_list.two_factor_reminder.mail.why'))
            ->line((string) __($this->linksToProfile
                ? 'capell-admin::users_list.two_factor_reminder.mail.how_profile'
                : 'capell-admin::users_list.two_factor_reminder.mail.how_sign_in'))
            ->action((string) __($this->linksToProfile
                ? 'capell-admin::users_list.two_factor_reminder.mail.action_profile'
                : 'capell-admin::users_list.two_factor_reminder.mail.action_sign_in'), $this->url);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('A two-factor reminder email could not be sent.', [
            'exception' => $exception?->getMessage(),
        ]);
    }
}
