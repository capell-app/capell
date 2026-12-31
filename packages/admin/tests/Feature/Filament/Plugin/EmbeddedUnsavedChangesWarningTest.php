<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Tests\Fixtures\Models\User;
use Override;
use Spatie\Permission\Models\Role;

/** The same questions where the application adds Capell embedded in its panel. */
final class EmbeddedUnsavedChangesWarningTest extends UnsavedChangesWarningTestCase
{
    protected static bool $embedded = true;

    #[Override]
    protected function signIn(): void
    {
        $user = User::factory()->createOne();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->forceFill([DeveloperTools::COLUMN => true])->save();
        Site::factory()->createOne();
        resolve(UserAccess::class)->assignGlobally($user, RoleTemplate::Administrator->value);

        $this->actingAs($user);
    }
}
