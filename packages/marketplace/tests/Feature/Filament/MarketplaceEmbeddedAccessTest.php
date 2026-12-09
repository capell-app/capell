<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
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

it('opens the Marketplace in an embedded install to the Developer role and not to a site admin', function (RoleTemplate $template, bool $expected): void {
    $user = User::factory()->createOne();
    resolve(UserAccess::class)->assignGlobally($user, $template->value);

    $this->actingAs($user);

    expect(MarketplacePage::canAccess())->toBe($expected)
        ->and(MarketplacePurchasesPage::canAccess())->toBe($expected);
})->with([
    'developer' => [RoleTemplate::Developer, true],
    'site admin' => [RoleTemplate::SiteAdmin, false],
]);
