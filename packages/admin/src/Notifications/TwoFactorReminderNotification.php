<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications;

use Capell\Admin\Notifications\Concerns\NamesTheSite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class TwoFactorReminderNotification extends Notification implements ShouldQueue
{
    use NamesTheSite;
    use Queueable;

    /** Empty for a reminder that was queued before an upgrade, when it did not carry the site's address. */
    private ?string $siteUrl = null;

    public function __construct(
        private readonly string $url,
        private readonly bool $opensProfile,
        private readonly string $requesterName,
        private readonly string $siteName,
    ) {}

    /** Where the heading of the email leads: the address of the site the person works on. */
    public function forSiteAt(?string $siteUrl): self
    {
        $this->siteUrl = $siteUrl;

        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = $this->mailFromSite($this->siteName, $this->url, $this->siteUrl)
            ->subject((string) __('capell-admin::users_list.two_factor_reminder.mail.subject', ['site' => $this->siteName]))
            ->greeting((string) __('capell-admin::users_list.two_factor_reminder.mail.greeting'))
            ->line($this->lineNaming('capell-admin::users_list.two_factor_reminder.mail.intro', ['requester' => $this->requesterName, 'site' => $this->siteName]))
            ->line((string) __('capell-admin::users_list.two_factor_reminder.mail.why'));

        if ($this->opensProfile) {
            return $message
                ->action((string) __('capell-admin::users_list.two_factor_reminder.mail.action_profile'), $this->url)
                ->line((string) __('capell-admin::users_list.two_factor_reminder.mail.how_profile'));
        }

        return $message
            ->action((string) __('capell-admin::users_list.two_factor_reminder.mail.action_sign_in'), $this->url)
            ->line((string) __('capell-admin::users_list.two_factor_reminder.mail.how_sign_in'));
    }
}
