<?php

declare(strict_types=1);

namespace Capell\Core\Data\Permissions;

use Spatie\LaravelData\Data;

/** How the permission sync after an extension install went, and which default roles gained something from it. */
final class ExtensionPermissionSyncData extends Data
{
    /** @param array<string, list<string>> $access package name => default roles that gained a permission of it */
    public function __construct(
        public bool $synced,
        public array $access = [],
    ) {}
}
