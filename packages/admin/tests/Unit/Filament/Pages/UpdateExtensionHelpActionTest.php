<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\Extensions\Tables\Actions\UpdateExtensionHelpAction;

/*
 * With `--with-dependencies` Composer leaves alone every package the project's own composer.json names. When the new
 * version needs a newer one of those, Composer then changes nothing and does not say why.
 */
it('names a command that also updates the packages the new version needs', function (): void {
    expect(UpdateExtensionHelpAction::command(['packageName' => 'capell-app/example']))
        ->toBe('composer update capell-app/example --with-all-dependencies && php artisan migrate');
});
