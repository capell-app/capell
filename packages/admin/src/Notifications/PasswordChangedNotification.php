<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications;

use Capell\Admin\Support\Auth\AccountLinkAddress;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Core\Support\Dates\DisplayDate;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/** Tells someone their admin password changed, so a change they did not make is noticed. */
final class PasswordChangedNotification extends Notification
{
    use Queueable;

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

        $message = (new MailMessage)
            ->subject((string) __('capell-admin::password_changed.subject', ['site' => $site]))
            ->line((string) __('capell-admin::password_changed.intro', ['site' => $site, 'when' => DisplayDate::dateTime(now())]));

        $resetUrl = $this->resetUrl();

        if ($resetUrl !== null) {
            $message->line((string) __('capell-admin::password_changed.not_you'))
                ->action((string) __('capell-admin::password_changed.action'), $resetUrl);
        }

        return $message->line((string) __('capell-admin::password_changed.if_you'));
    }

    private function resetUrl(): ?string
    {
        try {
            $panel = AdminLoginLinks::panel();

            return $panel->hasPasswordReset()
                ? resolve(AccountLinkAddress::class)->trusted((string) $panel->getRequestPasswordResetUrl())
                : null;
        } catch (Throwable) {
            return null;
        }
    }
}
