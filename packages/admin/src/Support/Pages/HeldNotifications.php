<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Filament\Notifications\NotificationMailbox;
use Override;

/** Holds back what is sent while a package works on the form, until it is known whether that went well. */
final class HeldNotifications extends NotificationMailbox
{
    /** @var list<array<string, mixed>> */
    private array $held = [];

    private function __construct(private readonly NotificationMailbox $mailbox) {}

    public static function hold(): self
    {
        $held = new self(resolve(NotificationMailbox::class));
        app()->instance(NotificationMailbox::class, $held);

        return $held;
    }

    /** @param  array<string, mixed>  $notification */
    #[Override]
    public function push(array $notification): void
    {
        $this->held[] = $notification;
    }

    /** Sends them on, without those that say something went well when it did not. */
    public function release(bool $withSuccess): void
    {
        app()->instance(NotificationMailbox::class, $this->mailbox);

        foreach ($this->held as $notification) {
            if ($withSuccess || ($notification['status'] ?? null) !== 'success') {
                $this->mailbox->push($notification);
            }
        }

        $this->held = [];
    }
}
