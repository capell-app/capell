<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\NavigationGroupPositionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\NavigationGroupResolver;
use Filament\Navigation\NavigationGroup;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);
});

it('offers four sidebar groups in order, keeping only website open', function (): void {
    $groups = collect(CapellAdmin::getNavigationGroups());

    expect($groups->map(fn (NavigationGroup $group): ?string => PlainLabel::from($group->getLabel()))->all())
        ->toBe(['Website', 'Design', 'Grow', 'Settings'])
        ->and($groups->map(fn (NavigationGroup $group): bool => $group->isCollapsed())->all())
        ->toBe([false, true, true, true])
        ->and($groups->every(fn (NavigationGroup $group): bool => $group->getIcon() === null))->toBeTrue();
});

it('keeps host supplied groups when the panel sets its own', function (): void {
    $custom = [NavigationGroup::make('Host group')];

    expect(CapellAdmin::setNavigationGroups($custom)->getNavigationGroups())->toBe($custom);
});

it('no longer adds a group when a package registers one', function (): void {
    $log = Log::spy();

    CapellAdmin::registerNavigationGroup(
        label: 'Bookings',
        position: NavigationGroupPositionEnum::After,
        relativeTo: 'capell-admin::navigation.group_marketing',
    );

    expect(collect(CapellAdmin::getNavigationGroups())->map(fn (NavigationGroup $group): ?string => PlainLabel::from($group->getLabel()))->all())
        ->not->toContain('Bookings');
    $log->shouldHaveReceived('debug')->withArgs(fn (string $message): bool => str_contains($message, 'registerNavigationGroup'))->once();
});

it('records navigation item replacements', function (): void {
    CapellAdmin::replaceNavigationItem('core.redirects', 'package.redirects');

    expect(CapellAdmin::getNavigationReplacements())->toBe(['core.redirects' => 'package.redirects']);
});

it('resolves cases, values, keys and labels to a fixed group', function (string|NavigationGroupEnum|null $group, ?NavigationGroupEnum $expected): void {
    expect(resolve(NavigationGroupResolver::class)->resolve($group))->toBe($expected);
})->with([
    'enum case' => [NavigationGroupEnum::Business, NavigationGroupEnum::Business],
    'case value' => ['marketing', NavigationGroupEnum::Marketing],
    'case translation key' => ['capell-admin::navigation.group_users', NavigationGroupEnum::Users],
    'case label' => ['Reports', NavigationGroupEnum::Reports],
    'unknown package group' => ['Bookings', NavigationGroupEnum::Settings],
    'retired group label' => ['Customers', NavigationGroupEnum::Settings],
    'retired monitoring label' => ['Insights & health', NavigationGroupEnum::Settings],
    'dashboard' => ['capell-admin::navigation.group_dashboard', null],
    'no group' => [null, null],
]);

it("gives the name of the site's own group, and none for Capell's", function (string|UnitEnum|null $group, ?string $expected): void {
    expect(resolve(NavigationGroupResolver::class)->ownName($group))->toBe($expected);
})->with([
    'own group' => ['Bookings', 'Bookings'],
    'own group with spaces round it' => [' Boat hire ', 'Boat hire'],
    'enum case' => [NavigationGroupEnum::Business, null],
    'case value' => ['marketing', null],
    'case translation key' => ['capell-admin::navigation.group_users', null],
    'case label' => ['Reports', null],
    'dashboard' => ['capell-admin::navigation.group_dashboard', null],
    'key without its text' => ['capell-admin::navigation.group_monitoring', null],
    'blank' => [' ', null],
    'no group' => [null, null],
]);

it('logs an unknown group label once', function (): void {
    $log = Log::spy();
    $resolver = new NavigationGroupResolver;

    $resolver->resolve('Tools');
    $resolver->resolve('Tools');
    $resolver->resolve(NavigationGroupEnum::Settings);

    $log->shouldHaveReceived('debug')->withArgs(fn (string $message, array $context): bool => $context === ['group' => 'Tools'])->once();
});
