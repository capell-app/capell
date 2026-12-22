<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Users;

use Capell\Admin\Support\Users\RoleLabel;
use Spatie\LaravelData\Data;

/** The roles one person holds on one site. */
final class PersonSiteRolesData extends Data
{
    public function __construct(
        public readonly int $siteId,
        public readonly string $siteName,
        /** @var list<int> */
        public readonly array $roleIds,
        /** @var list<string> stored role names, in alphabetical order */
        public readonly array $roleNames,
    ) {}

    /** The roles as a person reads them: "Editor and Author". */
    public function rolesInWords(): string
    {
        return RoleLabel::sentence($this->roleNames);
    }
}
