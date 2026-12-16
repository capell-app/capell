<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Core\Facades\CapellCore;

it('lists Theme Studio in Settings only while the visual editor is not installed', function (bool $installed): void {
    // Bug caught: two places to set the same colours, or none on a site without Layout Builder.
    CapellCore::partialMock()
        ->shouldReceive('isPackageAvailable')
        ->andReturnUsing(fn (string $package): bool => $package === 'capell-app/layout-builder' && $installed);

    expect(array_key_exists('theme_studio', SettingsPage::tabLabels()))->toBe(! $installed);
})->with(['with Layout Builder' => [true], 'without it' => [false]]);
