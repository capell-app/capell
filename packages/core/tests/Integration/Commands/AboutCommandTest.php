<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Artisan;

it('shows capell-app as installed in the about command', function (): void {
    expect(Artisan::call('about', ['--json' => true]))->toBe(0);

    $capell = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR)['capell'];

    expect($capell)->toHaveKey('capell', InstalledVersions::getPrettyVersion('capell-app/core'))
        ->and(implode(' ', array_keys($capell)))->not->toContain('blog');
});
