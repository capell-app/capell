<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\Extensions\Tables\Actions\UpdateExtensionHelpAction;

/*
 * With `--with-dependencies` Composer leaves alone every package the project's own composer.json names, so it changes
 * nothing when the new version needs a newer one of those. `migrate` alone leaves the stored pages as they were before
 * the update; `capell:upgrade` runs the migrations and clears those pages.
 */
it('names a command that brings what the new version needs and shows visitors the result', function (): void {
    expect(UpdateExtensionHelpAction::command(['packageName' => 'capell-app/example']))
        ->toBe('composer update capell-app/example --with-all-dependencies && php artisan capell:upgrade');
});
