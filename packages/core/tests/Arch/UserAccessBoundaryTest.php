<?php

declare(strict_types=1);

/*
 * Capell asks UserAccess about a user's roles instead of calling role methods
 * on the host's User model. A host model without Capell's or Spatie's traits
 * would otherwise fail with a fatal error the first time one of these runs.
 *
 * Only the default UserAccess implementation and the User model traits
 * themselves may call these methods. `$role->` and `$package->` calls are on
 * Spatie's Role model and on package data, not on a user. Nullsafe calls,
 * property chains and array elements are caught as well.
 */
it('keeps role method calls on the user model inside UserAccess and the user traits', function (): void {
    $packagesPath = dirname(__DIR__, 3);
    $allowed = [
        'core/src/Support/Permissions/TraitUserAccess.php',
        'core/src/Models/Concerns/HasSitePermissions.php',
        'admin/src/Models/Concerns/HasImpersonation.php',
    ];
    $pattern = '/(?<receiver>\$?\w+|\)|\])\s*\??->\s*(?<method>isGlobalAdmin|hasRole|hasAnyRole|hasAllRoles|hasExactRoles|assignRole|removeRole|syncRoles|getRoleNames|hasPermissionTo|hasAnyPermission|hasAllPermissions|checkPermissionTo|givePermissionTo|revokePermissionTo|syncPermissions|getPermissionNames|getAllPermissions|assignRoleForSite|assignGlobalRole|removeRoleForSite|getRolesForSite|hasRoleForSite|hasPermissionForSite|hasGlobalRole|getAssignedSiteIds|getAllAssignedSiteIds)\s*\(/';
    $nonUserReceivers = ['$role', '$package'];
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

        if (in_array($relative, $allowed, true)) {
            continue;
        }

        preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            if (! in_array($match['receiver'], $nonUserReceivers, true)) {
                $violations[] = $relative . ': ' . $match['receiver'] . '->' . $match['method'] . '()';
            }
        }
    }

    sort($violations);

    expect($violations)->toBe([], 'Ask Capell\Core\Contracts\Permissions\UserAccess instead of calling these on the user model.');
});
