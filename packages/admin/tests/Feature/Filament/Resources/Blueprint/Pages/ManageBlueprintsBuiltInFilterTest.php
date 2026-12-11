<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Core\Models\Blueprint;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('type');

it('opens Types on the types people added and keeps built-in types behind a filter', function (): void {
    Auth::logout();
    $builtIn = Blueprint::factory()->createOne(['name' => 'Shipped with Capell']);

    test()->actingAsAdmin();
    $added = Blueprint::factory()->createOne(['name' => 'Recipe']);

    expect($builtIn->created_by)->toBeNull()
        ->and($added->created_by)->not->toBeNull();

    Livewire::test(ManageBlueprints::class)
        ->assertCanSeeTableRecords([$added])
        ->assertCanNotSeeTableRecords([$builtIn])
        ->filterTable('built_in', true)
        ->assertCanSeeTableRecords([$builtIn])
        ->assertCanNotSeeTableRecords([$added])
        ->filterTable('built_in', null)
        ->assertCanSeeTableRecords([$builtIn, $added]);
});

it('says where the built-in types are when nobody has added one yet', function (): void {
    Auth::logout();
    Blueprint::factory()->createOne(['name' => 'Shipped with Capell']);
    test()->actingAsAdmin();

    Livewire::test(ManageBlueprints::class)
        ->assertSee(__('capell-admin::generic.no_added_blueprints'))
        ->filterTable('built_in', true)
        ->assertDontSee(__('capell-admin::generic.no_added_blueprints'));
});
