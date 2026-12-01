<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Users;

use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Override;

final class EditHostMember extends EditUser
{
    #[Override]
    public static function getResource(): string
    {
        return HostMemberResource::class;
    }
}
