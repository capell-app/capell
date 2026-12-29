<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications\Channels;

use Capell\Admin\Exceptions\SlackDeliveryFailedException;
use Capell\Admin\Support\Notifications\SlackConnection;
use GuzzleHttp\Client;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Hands a notification to Laravel's own Slack channel with the installation's connection. The connection is read here
 * and nowhere earlier, so a queued job never holds it.
 */
final readonly class SlackChannel
{
    private const int SECONDS_TO_CONNECT = 5;

    private const int SECONDS_TO_ANSWER = 10;

    public function __construct(private ?Client $http = null) {}

    /** @throws SlackDeliveryFailedException */
    public function send(object $notifiable, Notification $notification): void
    {
        $address = SlackConnection::isInstalled() ? SlackConnection::address() : null;

        throw_if($address === null, SlackDeliveryFailedException::notConnected());

        // A redirect would take the message somewhere nobody connected.
        $http = $this->http ?? new Client([
            'connect_timeout' => self::SECONDS_TO_CONNECT,
            'timeout' => self::SECONDS_TO_ANSWER,
            'allow_redirects' => false,
        ]);

        try {
            $status = new SlackWebhookChannel($http)->send(new AnonymousNotifiable()->route('slack', $address), $notification)?->getStatusCode();
        } catch (Throwable $throwable) {
            throw SlackDeliveryFailedException::because($throwable);
        }

        // Only a refusal throws by itself. A redirect is not followed, so the message is nowhere.
        throw_if($status === null || $status >= 300, SlackDeliveryFailedException::answered((int) $status));
    }
}
