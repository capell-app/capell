<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;

/**
 * Names for the tick boxes of the two notification screens. Livewire splits a name at each dot, and a group key may
 * have one.
 */
final class NotificationTicks
{
    /** No channel can be called this: a channel key starts with a letter or a number. */
    public const string ON = '_on';

    public static function row(string $key): string
    {
        return 'k' . substr(hash('sha256', $key), 0, 16);
    }

    public static function box(string $channel): string
    {
        return $channel === AdminNotificationGroupData::AS_THE_EXTENSION_SENDS ? self::ON : $channel;
    }

    /**
     * @param  list<string>  $possible
     * @param  list<string>  $ticked
     * @return array<string, bool>
     */
    public static function boxes(array $possible, array $ticked): array
    {
        $boxes = [];

        foreach ($possible as $channel) {
            $boxes[self::box($channel)] = in_array($channel, $ticked, true);
        }

        return $boxes;
    }

    /**
     * The ticked channels, from what the browser sent.
     *
     * @return list<string>
     */
    public static function channels(mixed $boxes): array
    {
        $ticked = array_keys(array_filter(is_array($boxes) ? $boxes : [], static fn (mixed $on): bool => filter_var($on, FILTER_VALIDATE_BOOL)));

        return array_map(static fn (int|string $box): string => $box === self::ON ? AdminNotificationGroupData::AS_THE_EXTENSION_SENDS : (string) $box, $ticked);
    }
}
