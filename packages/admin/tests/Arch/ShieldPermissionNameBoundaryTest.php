<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('builds permission names in one place, which works where Shield is not started', function (): void {
    $callers = [];

    foreach (Finder::create()->files()->name('*.php')->in([dirname(__DIR__, 2) . '/src', dirname(__DIR__, 2) . '/database']) as $file) {
        if (str_contains($file->getContents(), 'defaultPermissionKeyBuilder')) {
            $callers[] = $file->getFilename();
        }
    }

    expect($callers)->toBe(['ShieldPermissionName.php']);
});
