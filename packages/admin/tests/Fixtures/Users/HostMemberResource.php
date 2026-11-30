<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Users;

use Capell\Admin\Filament\Resources\Users\UserResource;
use Override;

/** A host's replacement users resource listing its own members model. */
final class HostMemberResource extends UserResource
{
    // Served from the users routes the panel already registers.
    protected static ?string $slug = 'users';

    #[Override]
    public static function getModel(): string
    {
        return HostMember::class;
    }
}
