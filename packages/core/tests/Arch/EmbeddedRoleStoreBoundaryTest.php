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

/*
 * The Gate asks the application's own rules first, and an application may let its super admin do everything. A
 * permission name of Capell's is therefore asked of CapellAbility. A policy question about a record stays with the Gate.
 */
const CAPELL_PERMISSION_ASKED_OF_THE_GATE = '/(?:->can(?:Any|not)?|->cannot|->allows|->denies|->authorize|Gate::(?:allows|denies|check|any|none|authorize)|@can(?:any|not)?)\(\s*\[?\s*(?:[\'"][A-Za-z_]+:[A-Z]|\\\\?\w*Permission::|\w+::\w*PERMISSION\b|\$\w*[pP]ermission(?:->value|->name\(\))?\s*\))/';

it("asks nobody's Gate for one of Capell's permissions by name", function (): void {
    $found = [];

    foreach (File::directories(dirname(__DIR__, 3)) as $package) {
        foreach ([$package . '/src', $package . '/routes', $package . '/resources/views'] as $folder) {
            foreach (is_dir($folder) ? File::allFiles($folder) : [] as $file) {
                if ($file->getExtension() === 'php' && preg_match(CAPELL_PERMISSION_ASKED_OF_THE_GATE, $file->getContents()) === 1) {
                    $found[] = basename((string) $package) . '/' . basename($folder) . '/' . $file->getRelativePathname();
                }
            }
        }
    }

    // CapellAbility itself asks the Gate, in Capell's own admin only.
    expect($found)->toBe(['admin/src/Support/Permissions/CapellAbility.php']);
});

it('notices each way of asking the Gate by name, and leaves questions about a record alone', function (string $code, int $matches): void {
    expect(preg_match(CAPELL_PERMISSION_ASKED_OF_THE_GATE, $code))->toBe($matches);
})->with([
    ['$user->can("View:ReportPage")', 1],
    ['auth()->user()?->can(self::MANAGE_PERMISSION)', 1],
    ['Gate::forUser($user)->allows(CapellPermission::RollbackPage->name())', 1],
    ['Gate::allows($permission)', 1],
    ['$user->can("update", $page)', 0],
    ['Gate::forUser($actor)->allows($permission, $record)', 0],
    ['CapellAbility::allows(self::MANAGE_PERMISSION)', 0],
]);
