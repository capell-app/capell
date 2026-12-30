<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications;

use Capell\Admin\Actions\SlowPages\DescribeSlowPageAction;
use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Capell\Core\Data\Diagnostics\SlowPageData;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/** Sent by the scheduler itself, so it also arrives where no queue worker runs. */
final class SlowPagesNotification extends Notification
{
    use ChoosesNotificationChannels;

    private const int NAMED = 5;

    /** @param  list<SlowPageData>  $pages */
    public function __construct(public readonly array $pages) {}

    public function notificationGroup(): AdminNotificationGroupEnum
    {
        return AdminNotificationGroupEnum::SlowPages;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->pages);
        $message = (new MailMessage)
            ->subject(trans_choice('capell-admin::slow_pages.mail.subject', $count, ['count' => $count, 'site' => config('app.name')]))
            ->line(trans_choice('capell-admin::slow_pages.mail.intro', $count));

        foreach (array_slice($this->pages, 0, self::NAMED) as $page) {
            $row = DescribeSlowPageAction::run($page);
            // The email is written in Markdown, where square brackets have a meaning. A page name is plain text.
            $title = str_replace(['[', ']'], ['(', ')'], $row->title);
            $message->line($title . ': ' . $row->summary . '. ' . $row->reason);
        }

        if ($count > self::NAMED) {
            $message->line(trans_choice('capell-admin::slow_pages.mail.more', $count - self::NAMED, ['count' => $count - self::NAMED]));
        }

        return $message
            ->action((string) __('capell-admin::slow_pages.mail.button'), $this->siteHealthUrl())
            ->line((string) __('capell-admin::slow_pages.mail.footer'));
    }

    private function siteHealthUrl(): string
    {
        try {
            return SiteHealthPage::getUrl() . '#slow-pages';
        } catch (Throwable) {
            return (string) config('app.url', '/');
        }
    }
}
