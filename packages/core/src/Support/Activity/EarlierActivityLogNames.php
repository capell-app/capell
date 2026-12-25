<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

// The User model of an application made with an earlier starter kit imports two names that version 5 of the activity log
// dropped. The file belongs to the owner, so no update changes it, and without these names neither the site nor artisan
// starts. Composer's own loader comes first, so with version 4 this is never asked for a name that exists.
// The name from version 5 stays a string, because with version 4 that class does not exist.
spl_autoload_register(static function (string $name): void {
    $current = match ($name) {
        LogsActivity::class => __NAMESPACE__ . '\\LogsActivity',
        LogOptions::class => __NAMESPACE__ . '\\EarlierLogOptions',
        default => null,
    };

    if ($current !== null && class_exists('Spatie\\Activitylog\\Support\\LogOptions')) {
        class_alias($current, $name);
    }
});
