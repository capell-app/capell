<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/** Sent when an administrator forces a password reset: says what happened and links to choosing a new password. */
final class AdminPasswordResetNotification extends Notification
{
    use Queueable;

    public function __construct(
        #[SensitiveParameter]
        private readonly string $url,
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
        $site = (string) config('app.name');

        return (new MailMessage)
            ->subject((string) __('capell-admin::password_changed.reset.subject', ['site' => $site]))
            ->line((string) __('capell-admin::password_changed.reset.intro', ['site' => $site]))
            ->action((string) __('capell-admin::password_changed.reset.action'), $this->url)
            ->line((string) __('capell-admin::password_changed.reset.expiry', ['minutes' => (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire', 60)]));
    }
}
