<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Marketplace\Filament\Pages\MarketplacePage;
use Capell\Marketplace\Filament\Pages\MarketplacePurchasesPage;
use Capell\Tests\Fixtures\Models\User;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['capell.install.mode' => 'embedded']);
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    config(['capell.install.mode' => 'standalone']);
});

it('opens the Marketplace in an embedded install to someone with developer tools on and not to an administrator alone', function (bool $developerTools, bool $expected): void {
    $user = User::factory()->createOne();
    resolve(UserAccess::class)->assignGlobally($user, RoleTemplate::Administrator->value);
    $user->forceFill([DeveloperTools::COLUMN => $developerTools])->save();

    $this->actingAs($user);

    expect(MarketplacePage::canAccess())->toBe($expected)
        ->and(MarketplacePurchasesPage::canAccess())->toBe($expected);
})->with([
    'developer tools on' => [true, true],
    'administrator only' => [false, false],
]);
