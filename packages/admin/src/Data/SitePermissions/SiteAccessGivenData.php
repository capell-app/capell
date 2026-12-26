<?php

declare(strict_types=1);

namespace Capell\Admin\Data\SitePermissions;

use Spatie\LaravelData\Data;

/** What giving somebody roles on their sites changed, so the page can say it. */
final class SiteAccessGivenData extends Data
{
    public function __construct(
        /** They hold a role on a site that they did not hold there before. */
        public bool $rolesAdded = false,
        /** They were given the sign-in role, which they did not have before. */
        public bool $signInGiven = false,
    ) {}

    public function and(self $other): self
    {
        return new self($this->rolesAdded || $other->rolesAdded, $this->signInGiven || $other->signInGiven);
    }
}
