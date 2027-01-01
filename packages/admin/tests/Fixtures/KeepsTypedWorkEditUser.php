<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Filament\Concerns\KeepsTypedWork;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;

/** An edit screen that is no page editor, with a password among its fields. */
final class KeepsTypedWorkEditUser extends EditUser
{
    use KeepsTypedWork;

    /** This screen is not registered, so it has no address of its own. */
    protected function newerSaveUrl(): string
    {
        return '/';
    }
}
