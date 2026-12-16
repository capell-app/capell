<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\SettingsPage;

it('lists Theme Studio in Settings only while no package edits it elsewhere', function (bool $edited): void {
    // Bug caught: two places to set the same colours, or none on a site without Layout Builder.
    config()->set('capell-admin.settings.groups_edited_elsewhere', $edited ? ['theme_studio'] : []);

    expect(array_key_exists('theme_studio', SettingsPage::tabLabels()))->toBe(! $edited);
})->with(['edited elsewhere' => [true], 'not edited elsewhere' => [false]]);
