<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Notifications;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

final class NotificationChannelData extends Data
{
    /**
     * @param  string  $key  What is stored with people's choices, so it never changes.
     * @param  string  $via  What Laravel calls the channel: a driver name such as "mail", or a channel class.
     * @param  Closure(): string  $label
     * @param  list<string>  $messageMethods  A notification can use the channel when it has one of these, such as "toMail".
     * @param  bool  $shared  Everybody reads the same place, so a message for several people is sent there once.
     * @param  (Closure(): bool)|null  $isReady  Whether it can be offered at all, such as after it has been connected.
     * @param  (Closure(Model): bool)|null  $reaches  Whether it can reach this person.
     */
    public function __construct(
        public string $key,
        public string $via,
        public Closure $label,
        public array $messageMethods,
        public bool $shared = false,
        public ?Closure $isReady = null,
        public ?Closure $reaches = null,
    ) {}

    public function label(): string
    {
        return ($this->label)();
    }

    public function isReady(): bool
    {
        return ! $this->isReady instanceof Closure || ($this->isReady)();
    }

    public function reaches(Model $person): bool
    {
        return ! $this->reaches instanceof Closure || ($this->reaches)($person);
    }

    public function carries(object $notification): bool
    {
        return array_any($this->messageMethods, static fn (string $method): bool => method_exists($notification, $method));
    }
}
