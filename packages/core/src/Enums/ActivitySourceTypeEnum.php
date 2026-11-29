<?php

declare(strict_types=1);

namespace Capell\Core\Enums;

/** Where a visit arrived from, as the activity counter records it per day. */
enum ActivitySourceTypeEnum: string
{
    /** Another site's hostname, from the browser's referrer. */
    case Referrer = 'referrer';

    /** A campaign's `utm_source`, `utm_medium` and `utm_campaign`, from the landing address. */
    case Campaign = 'campaign';
}
