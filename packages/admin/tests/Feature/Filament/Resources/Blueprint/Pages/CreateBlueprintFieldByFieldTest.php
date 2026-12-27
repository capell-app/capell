<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Core\Models\Blueprint;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('blueprint');

it('saves a new blueprint that is filled in one field after the other, as a browser does', function (string $type, string $mode): void {
    test()->actingAsAdmin();

    Livewire::test(ManageBlueprints::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.creation_mode', $mode)
        ->set('mountedActions.0.data.name', 'Article')
        ->set('mountedActions.0.data.key', 'article')
        ->set('mountedActions.0.data.type', $type)
        ->call('callMountedAction')
        ->assertHasNoFormErrors();

    // Nobody switched anything off, so visitors can reach its pages and find them in lists and the sitemap.
    $blueprint = Blueprint::query()->accessible()->listable()->where('key', 'article')->first();

    expect($blueprint?->name)->toBe('Article')
        ->and($blueprint?->getMeta('sitemap'))->not->toBeFalse();
})->with([
    'a page blueprint' => ['page', 'basic'],
    'a page blueprint with its own settings' => ['page', 'custom'],
    'a site blueprint' => ['site', 'basic'],
]);
