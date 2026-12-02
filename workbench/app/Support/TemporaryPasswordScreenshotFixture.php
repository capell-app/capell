<?php

declare(strict_types=1);

namespace Workbench\App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use LogicException;

/**
 * An administrator who has been given a temporary password, as Capell Cloud does for a new site. The
 * runner signs in as this user through its own `temporary-password` profile, so the admin panel opens
 * on the change-password page and other captures keep the ordinary admin session.
 */
final class TemporaryPasswordScreenshotFixture
{
    public const string EMAIL = 'temporary.password@example.test';

    public static function initialize(): void
    {
        $model = config()->string('auth.providers.users.model');
        $user = $model::query()->firstOrNew(['email' => self::EMAIL]);
        throw_unless($user instanceof Model, LogicException::class, 'The screenshot user model must be an Eloquent model.');

        $user->forceFill([
            'name' => 'New site owner',
            'password' => Hash::make('password'),
            'must_change_password' => true,
        ])->save();

        if (method_exists($user, 'syncRoles')) {
            $user->syncRoles([config()->string('capell.roles.super_admin', 'super_admin')]);
        }
    }
}
