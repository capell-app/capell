<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\ListAdminTranslationLocalesAction;
use Illuminate\Support\Facades\File;

it('scans the admin translation folders once per request', function (): void {
    $parent = lang_path('vendor/capell-admin');
    $createdParent = ! is_dir($parent);
    $directory = $parent . '/zz_' . getmypid();

    expect(ListAdminTranslationLocalesAction::run())->toContain('en')
        ->not->toContain(basename($directory));

    File::ensureDirectoryExists($directory);

    try {
        // Same request: the first scan is reused, so a folder added since is not seen yet.
        expect(ListAdminTranslationLocalesAction::run())->not->toContain(basename($directory));

        // A new request (or queued job) scans again.
        app()->forgetScopedInstances();

        expect(ListAdminTranslationLocalesAction::run())->toContain(basename($directory));
    } finally {
        File::deleteDirectory($createdParent ? $parent : $directory);
    }
});
