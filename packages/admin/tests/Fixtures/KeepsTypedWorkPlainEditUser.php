<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Filament\Concerns\KeepsTypedWork;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Filament\Resources\Pages\EditRecord;

/** An edit screen with no check for newer saves of its own, as a package may have. */
final class KeepsTypedWorkPlainEditUser extends EditRecord
{
    use KeepsTypedWork;

    protected static string $resource = UserResource::class;
}
