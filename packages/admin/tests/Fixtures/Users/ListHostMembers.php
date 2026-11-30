<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Users;

use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Override;

final class ListHostMembers extends ListUsers
{
    #[Override]
    public static function getResource(): string
    {
        return HostMemberResource::class;
    }
}
