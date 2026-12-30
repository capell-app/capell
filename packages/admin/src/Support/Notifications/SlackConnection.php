<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Enums\NotificationChannelEnum;
use Capell\Admin\Models\AdminNotificationChannel;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The installation's one connection to Slack: the address of an incoming webhook, which can write to one Slack channel
 * and read nothing. It is a secret. It is stored encrypted, and nothing but the sender ever reads it.
 */
final class SlackConnection
{
    /** Laravel's own Slack channel, which a site adds when it wants Slack. */
    public const string PACKAGE = 'laravel/slack-notification-channel';

    private const string ADDRESS = '#^https://hooks\.slack(-gov)?\.com/services/[A-Za-z0-9/_-]+$#D';

    public static function isInstalled(): bool
    {
        return class_exists(SlackWebhookChannel::class);
    }

    public static function isReady(): bool
    {
        return self::isInstalled() && self::address() !== null;
    }

    public static function isAddress(#[SensitiveParameter] string $address): bool
    {
        return preg_match(self::ADDRESS, $address) === 1;
    }

    /** The name an administrator gave the connection, such as "#website". */
    public static function label(): ?string
    {
        return self::stored()?->connection_label;
    }

    public static function connect(#[SensitiveParameter] string $address, string $label): void
    {
        throw_unless(self::isAddress($address), InvalidArgumentException::class, 'This is not the address of a Slack webhook.');

        // After the application key has changed the old address cannot be read, and Eloquent reads it to save a new one.
        if (self::address() === null) {
            self::disconnect();
        }

        AdminNotificationChannel::query()->updateOrCreate(
            ['channel' => NotificationChannelEnum::Slack->value],
            ['connection' => $address, 'connection_label' => $label, 'last_failed_at' => null],
        );
    }

    /** People's choices for Slack stay, and count again when it is connected again. */
    public static function disconnect(): void
    {
        AdminNotificationChannel::query()->where('channel', NotificationChannelEnum::Slack->value)->delete();
    }

    /** For the sender only. */
    public static function address(): ?string
    {
        try {
            return self::stored()?->connection;
        } catch (DecryptException) {
            // The application key has changed, so Slack has to be connected again.
            return null;
        }
    }

    private static function stored(): ?AdminNotificationChannel
    {
        if (! resolve(RuntimeSchemaState::class)->hasTable((new AdminNotificationChannel)->getTable())) {
            return null;
        }

        return AdminNotificationChannel::query()->where('channel', NotificationChannelEnum::Slack->value)->first();
    }
}
