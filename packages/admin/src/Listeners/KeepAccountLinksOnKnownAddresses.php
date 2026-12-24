<?php

declare(strict_types=1);

namespace Capell\Admin\Listeners;

use Capell\Admin\Support\Auth\AccountLinkAddress;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Auth\Notifications\VerifyEmailChange;
use Illuminate\Notifications\Events\NotificationSending;

/** Filament builds these links itself, on any panel, so they are checked as the email is about to go. */
final readonly class KeepAccountLinksOnKnownAddresses
{
    public function __construct(private AccountLinkAddress $address) {}

    /** False stops the email. */
    public function handle(NotificationSending $event): ?false
    {
        $notification = $event->notification;

        // The two emails about a new address share one signature: signing either again would break the pair.
        // Neither goes out until the address is known, and the log and Site Health say which setting to correct.
        if ($notification instanceof VerifyEmailChange) {
            return $this->address->trusted($notification->url) === $notification->url ? null : false;
        }

        if ($notification instanceof NoticeOfEmailChangeRequest) {
            return $this->address->trusted($notification->blockVerificationUrl) === $notification->blockVerificationUrl ? null : false;
        }

        if ($notification instanceof ResetPassword || $notification instanceof VerifyEmail) {
            $notification->url = $this->address->trusted($notification->url);
        }

        return null;
    }
}
