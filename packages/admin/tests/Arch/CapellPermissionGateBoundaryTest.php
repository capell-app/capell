<?php

declare(strict_types=1);

use Capell\Admin\Support\Permissions\CapellAbility;

/*
 * Resource and page permission names ("Update:Page", "View:SettingsPage") follow
 * the host's Shield pattern, so in an embedded install the host's own roles may
 * hold a permission of the same name. Capell code must ask CapellAbility, which
 * asks only Capell's role store when embedded, instead of the Gate directly.
 * Policy abilities such as `update` on a record still go through the Gate.
 */
it('asks CapellAbility, not the Gate, about resource and page permission names', function (): void {
    $packagesPath = dirname(__DIR__, 3);
    $pattern = '/(->can|->cannot|Gate::(?:forUser\([^)]*\)->)?(?:allows|denies|check|any|none))\(\s*(?:ResourceEnum::|self::permission\(|static::permission\(|MarketplacePermission::|[\'"][A-Z][A-Za-z]*:[A-Za-z]+[\'"]|\$permission\s*\))/';
    $violations = [];

    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($packagesPath, FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($packagesPath) + 1));
        if ($file->getExtension() !== 'php') {
            continue;
        }

        if (preg_match('#^[^/]+/src/#', $relative) !== 1) {
            continue;
        }

        if ($relative === 'admin/src/Support/Permissions/CapellAbility.php') {
            continue;
        }

        preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $matches);

        foreach ($matches[0] as $match) {
            $violations[] = $relative . ': ' . trim($match);
        }
    }

    sort($violations);

    expect($violations)->toBe([], 'Use ' . CapellAbility::class . '::allows() or allowsFor().');
});
