<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Permissions\ShieldPermissionName;

/** @return array{trait: string, enum: string, resource: string} */
function permissionNamesForEveryRole(): array
{
    $resolver = new class
    {
        use ResolvesShieldPermission;

        public static function name(string $affix, string $subject): string
        {
            return self::permission($affix, $subject);
        }
    };

    return [
        'trait' => $resolver::name('view_any', 'Workspace'),
        'enum' => CapellPermission::PublishPage->name(),
        'resource' => ResourceEnum::Page->permission('update'),
    ];
}

/** A server that runs only the public role never starts Shield, so neither its service nor its merged settings exist. */
function stopShield(mixed $settings): void
{
    app()->offsetUnset('filament-shield');
    FilamentShield::clearResolvedInstance('filament-shield');
    config()->set('filament-shield', $settings);
}

it('writes the names Shield writes where Shield is not started and has no settings', function (): void {
    $withShield = permissionNamesForEveryRole();

    stopShield(null);

    expect($withShield)->toBe(['trait' => 'ViewAny:Workspace', 'enum' => 'Publish:Page', 'resource' => 'Update:Page'])
        ->and(permissionNamesForEveryRole())->toBe($withShield);
});

it('keeps the name format of the site where Shield is not started', function (): void {
    config()->set('filament-shield.permissions', ['separator' => '_', 'case' => 'snake']);
    $withShield = permissionNamesForEveryRole();

    stopShield(['permissions' => ['separator' => '_', 'case' => 'snake']]);

    expect($withShield)->toBe(['trait' => 'view_any_workspace', 'enum' => 'publish_page', 'resource' => 'update_page'])
        ->and(permissionNamesForEveryRole())->toBe($withShield);
});

it('fills in Shield defaults where the settings of the site leave out the name format', function (): void {
    $withShield = permissionNamesForEveryRole();

    stopShield(['super_admin' => ['name' => 'owner']]);

    expect(permissionNamesForEveryRole())->toBe($withShield);
});

it('writes the name Shield itself writes, with Shield and without it', function (string $case, string $separator): void {
    $settings = ['separator' => $separator, 'case' => $case];
    config()->set('filament-shield.permissions', $settings);
    $subjects = [['view_any', 'PageUrl'], ['forceDelete', 'page_url'], ['publish', 'Page'], ['view', 'RecentlyDeletedPage'], ['restore', '']];
    $byShield = array_map(static fn (array $name): string => FilamentShield::defaultPermissionKeyBuilder($name[0], $separator, $name[1], $case), $subjects);
    $byCapell = static fn (): array => array_map(static fn (array $name): string => ShieldPermissionName::for(...$name), $subjects);

    expect($byCapell())->toBe($byShield);

    stopShield(['permissions' => $settings]);

    expect($byCapell())->toBe($byShield);
})->with(['pascal', 'camel', 'snake', 'lower_snake', 'upper_snake', 'kebab'])->with([':', '_', '.', '::', '']);

it('leaves a key builder of the application out in every role, as Capell always did', function (): void {
    FilamentShield::buildPermissionKeyUsing(static fn (): string => 'own-name');

    expect(ShieldPermissionName::for('update', 'Page'))->toBe('Update:Page');

    stopShield(null);

    expect(ShieldPermissionName::for('update', 'Page'))->toBe('Update:Page');
});
