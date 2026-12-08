<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Users;

use Spatie\LaravelData\Data;

final class TwoFactorReminderResultData extends Data
{
    public function __construct(
        /** Reminders queued. */
        public readonly int $sent,
        /** People who already sign in with two-factor. */
        public readonly int $alreadyOn,
        /** People still to accept an invitation, with no admin access, or with no email address. */
        public readonly int $skipped,
    ) {}
}
