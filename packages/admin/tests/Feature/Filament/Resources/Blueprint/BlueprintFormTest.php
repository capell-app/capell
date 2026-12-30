<?php

declare(strict_types=1);

use Capell\Admin\Actions\Blueprints\UpdateBlueprintAction;
use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Schemas\Contracts\HasSchemas;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('type');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @return array<string, Field> */
function openBlueprintFields(Testable $page): array
{
    $livewire = $page->instance();
    assert($livewire instanceof HasActions && $livewire instanceof HasSchemas);

    return $livewire->getSchema((string) $livewire->getMountedActionSchemaName())?->getFlatFields() ?? [];
}

/** Whether the open form offers this field to a person. */
function blueprintFormOffers(Testable $page, string $name): bool
{
    return collect(openBlueprintFields($page))->contains(
        fn (Field $field): bool => $field->getName() === $name && $field->isVisible(),
    );
}

/** The key stands behind a small button, and its box waits for that button. */
function blueprintKeyWaitsForItsButton(Testable $page): bool
{
    $key = collect(openBlueprintFields($page))
        ->first(fn (Field $field): bool => $field->getName() === 'key');

    return $key instanceof Field && str_contains((string) $key->getVisibleJs(), 'edit_key');
}

it('shows the key as a small line and names the type in the title, wherever a blueprint is opened', function (Closure $open, string $title): void {
    $page = $open();

    $page->assertMountedActionModalSee($title);

    expect(blueprintKeyWaitsForItsButton($page))->toBeTrue()
        ->and(blueprintFormOffers($page, 'type'))->toBeFalse();
})->with([
    'the list of blueprints' => [
        fn (): Testable => Livewire::test(ManageBlueprints::class)->mountTableAction(EditAction::class, Blueprint::factory()->site()->createOne()),
        'Edit Site Blueprint',
    ],
    'a site row' => [
        fn (): Testable => Livewire::test(ListSites::class)->mountTableAction('edit-blueprint', Site::factory()->type(Blueprint::factory()->site()->createOne())->createOne()),
        'Edit Site Blueprint',
    ],
    'a page row' => [
        fn (): Testable => Livewire::test(ListPages::class)->mountTableAction('edit-blueprint', Page::factory()->createOne()),
        'Edit Page Blueprint',
    ],
]);

it('shows the key of a theme opened from a site row as a small line', function (): void {
    Blueprint::factory()->theme()->default()->create();
    $site = Site::factory()->theme(Theme::factory()->createOne())->createOne();

    expect(blueprintKeyWaitsForItsButton(Livewire::test(ListSites::class)->mountTableAction('edit-theme', $site)))->toBeTrue();
});

it('keeps the type of a stored blueprint, whatever is sent', function (): void {
    $blueprint = Blueprint::factory()->site()->createOne();

    Livewire::test(ManageBlueprints::class)
        ->mountTableAction(EditAction::class, $blueprint)
        ->set('mountedActions.0.data.type', 'page')
        ->set('mountedActions.0.data.name', 'Renamed')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($blueprint->refresh()->name)->toBe('Renamed')
        ->and($blueprint->getRawOriginal('type'))->toBe('site');

    UpdateBlueprintAction::run($blueprint, ['type' => 'page', 'name' => 'Renamed again']);

    expect($blueprint->refresh()->name)->toBe('Renamed again')
        ->and($blueprint->getRawOriginal('type'))->toBe('site');
});

it('still refuses a key that another blueprint of the type has', function (): void {
    Blueprint::factory()->site()->createOne(['key' => 'taken']);
    $blueprint = Blueprint::factory()->site()->createOne(['key' => 'own']);

    Livewire::test(ManageBlueprints::class)
        ->mountTableAction(EditAction::class, $blueprint)
        ->fillForm(['key' => 'taken'])
        ->callMountedAction()
        ->assertHasFormErrors(['key']);

    expect($blueprint->refresh()->key)->toBe('own');
});

it('lets the type be chosen for a new blueprint, and the title follows', function (): void {
    $page = Livewire::test(ManageBlueprints::class)->mountAction('create');

    expect(blueprintFormOffers($page, 'type'))->toBeTrue()
        ->and(blueprintKeyWaitsForItsButton($page))->toBeFalse();
    $page->assertMountedActionModalSee('New Blueprint');

    $page->fillForm(['type' => 'site'])->assertMountedActionModalSee('New Site Blueprint');

    // Somebody who chose the wrong one can still choose again.
    expect(blueprintFormOffers($page, 'type'))->toBeTrue();
    $page->fillForm(['type' => 'page'])->assertMountedActionModalSee('New Page Blueprint');
});
