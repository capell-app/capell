<?php

declare(strict_types=1);

namespace Capell\Core\Enums\Diagnostics;

/** Why no stored copy could answer a visitor's page, read from the request and the answer alone. */
enum NotStoredReason: string
{
    case SignedIn = 'signed_in';
    case Question = 'question';
    case SetsCookie = 'sets_cookie';
    case MarkedPrivate = 'marked_private';

    /** The page itself forbids it, so no visit is ever answered from a copy. The others are about one visit. */
    public function isEveryVisit(): bool
    {
        return $this === self::SetsCookie || $this === self::MarkedPrivate;
    }
}
