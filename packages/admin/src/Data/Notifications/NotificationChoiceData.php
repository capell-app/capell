<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Notifications;

use Spatie\LaravelData\Data;

/** One row of the Notifications screen: what somebody gets from a group, and what they may change. */
final class NotificationChoiceData extends Data
{
    /**
     * @param  list<string>  $offered  channels that can be ticked
     * @param  list<string>  $chosen  channels it is sent by now
     */
    public function __construct(
        public readonly AdminNotificationGroupData $group,
        public readonly array $offered,
        public readonly array $chosen,
        public readonly bool $mayChange,
    ) {}
}
