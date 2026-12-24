<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\EmbeddedAbilityGate;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Capell\Core\Support\Permissions\EmbeddedUserQuestions;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\NoRoleTemplatePermissions;
use Illuminate\Support\Facades\File;

/*
 * The embedded role store answers from Capell's own table. Referencing a Spatie
 * permission class here would read or write the host's role tables.
 */
arch('the embedded role store never references Spatie permission classes')
    ->expect([
        EmbeddedUserAccess::class,
        EmbeddedUserQuestions::class,
        EmbeddedAbilityGate::class,
        RoleAssignment::class,
        RoleTemplate::class,
        RoleTemplatePermissions::class,
        NoRoleTemplatePermissions::class,
        InstallMode::class,
        DeveloperTools::class,
        HostUserType::class,
    ])
    ->not->toUse('Spatie\Permission');

/*
 * In an application's own panel the signed-in person's User model answers for the application's roles, not
 * Capell's. UserAccess, or CapellAbility for a permission name, asks the right one in both kinds of install.
 */
it("asks nobody's user model for a role or a permission directly", function (): void {
    $asksTheModel = '/->(?:hasRole|hasAnyRole|hasAllRoles|hasExactRoles|hasPermissionTo|hasAnyPermission|hasAllPermissions|checkPermissionTo|getAllPermissions|getRoleNames|getAssignedSiteIds|isGlobalAdmin)\(/';
    $allowed = [
        // The answer for a standalone install, and the trait on the User model that it asks.
        'core/src/Support/Permissions/TraitUserAccess.php',
        'core/src/Models/Concerns/HasSitePermissions.php',
        // About a package's or a role record's own rights, not a person's.
        'core/src/Support/Install/PackageWorkflowPlanner.php',
        'core/src/Support/Install/ThemePackageCandidates.php',
        'core/src/Support/Packages/PackageRoleResolver.php',
        'admin/src/Actions/GrantCapellDefaultRolePermissionsAction.php',
        'admin/src/Actions/GrantDeclaredPermissionRolesAction.php',
    ];
    $found = [];

    foreach (File::directories(dirname(__DIR__, 3)) as $package) {
        foreach (is_dir($package . '/src') ? File::allFiles($package . '/src') : [] as $file) {
            $path = basename((string) $package) . '/src/' . $file->getRelativePathname();

            if ($file->getExtension() === 'php' && ! in_array($path, $allowed, true) && preg_match($asksTheModel, $file->getContents()) === 1) {
                $found[] = $path;
            }
        }
    }

    expect($found)->toBe([]);
});
