<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Autoload;

use Capell\Admin\Filament\Pages\AbstractPackageSettingsPage;
use Override;
use RuntimeException;

/** A package settings page whose access check fails, as a broken package would. */
final class ThrowingPackageSettingsPage extends AbstractPackageSettingsPage
{
    protected static string $settingsGroup = 'throwing-settings-test';

    #[Override]
    public static function canAccess(): bool
    {
        throw new RuntimeException('Package settings page failed');
    }
}
