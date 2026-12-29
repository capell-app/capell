<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Blueprints\BlueprintResource;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class)
    ->group('type');

it('admin can see blueprints', function (): void {
    test()->actingAsAdmin();

    get(BlueprintResource::getUrl())
        ->assertOk();
});

it('cannot see blueprints', function (): void {
    test()->actingAsUser();

    get(BlueprintResource::getUrl())
        ->assertForbidden();
});

it('uses blueprint labels', function (): void {
    test()->actingAsAdmin();

    get(BlueprintResource::getUrl())
        ->assertOk()
        ->assertSeeText('Blueprints');

    expect(BlueprintResource::getNavigationLabel())->toBe('Blueprints')
        ->and(BlueprintResource::getModelLabel())->toBe('blueprint')
        ->and(BlueprintResource::getPluralModelLabel())->toBe('blueprints');
});
