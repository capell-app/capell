<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Admin\Filament\Resources\Sites\Pages\CreateSite;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\Models\Blueprint;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @return list<string>
 */
function wizardStepFieldNames(Step $step): array
{
    return array_values(array_map(
        static fn (Field $field): string => $field->getName(),
        array_filter(
            $step->getChildSchema()?->getFlatComponents(withHidden: true) ?? [],
            static fn (mixed $component): bool => $component instanceof Field,
        ),
    ));
}

/**
 * Every visible field's state path, once per field. Filament's own flat list is keyed by
 * state path, so it would hide a field that the form shows twice.
 *
 * @return list<string>
 */
function visibleFieldStatePaths(Schema $schema): array
{
    $paths = [];

    foreach ($schema->getComponents() as $component) {
        if (! $component instanceof Component) {
            continue;
        }

        if ($component instanceof Field) {
            $paths[] = (string) $component->getStatePath();
        }

        foreach ($component->getChildSchemas() as $childSchema) {
            $paths = [...$paths, ...visibleFieldStatePaths($childSchema)];
        }
    }

    return $paths;
}

it('asks for the site order and status on the last step of the Create Site wizard', function (): void {
    Blueprint::factory()->site()->default()->create();

    $page = Livewire::test(CreateSite::class)->assertSuccessful()->instance();

    $wizard = array_find(
        $page->form->getFlatComponents(withHidden: true),
        static fn (mixed $component): bool => $component instanceof Wizard,
    );
    throw_unless($wizard instanceof Wizard, RuntimeException::class, 'Create Site must be a wizard.');

    $steps = array_values(array_filter(
        $wizard->getChildSchema()?->getComponents(withHidden: true) ?? [],
        static fn (mixed $component): bool => $component instanceof Step,
    ));

    expect($steps)->toHaveCount(3)
        ->and(wizardStepFieldNames($steps[0]))->toContain('name', 'theme_id')->not->toContain('order')
        ->and(wizardStepFieldNames($steps[0]))->not->toContain('status')
        ->and(wizardStepFieldNames($steps[2]))->toContain('order', 'status');
});

it('draws a section inside the Create Site wizard without a card of its own', function (): void {
    Blueprint::factory()->site()->default()->create();

    $html = (string) test()->get(SiteResource::getUrl('create'))->assertSuccessful()->getContent();

    throw_if($html === '', RuntimeException::class, 'The Create Site page rendered nothing.');

    $document = new DOMDocument;
    @$document->loadHTML($html);
    $sections = new DOMXPath($document)->query('//section[contains(concat(" ", normalize-space(@class), " "), " fi-section ")]');
    assert($sections instanceof DOMNodeList);

    $carded = [];

    foreach ($sections as $section) {
        assert($section instanceof DOMElement);

        if (! str_contains($section->getAttribute('class'), 'fi-section-not-contained')) {
            $carded[] = trim((string) $section->getElementsByTagName('h3')->item(0)?->textContent);
        }
    }

    expect($sections->length)->toBeGreaterThan(0)
        ->and($carded)->toBe([]);
});

it('shows the admin icon and description once on Page blueprint edit', function (): void {
    $blueprint = Blueprint::factory()->page()->create([
        'admin' => [
            'type_configurator' => 'page',
            'configurator' => 'Default',
            'icon' => 'heroicon-o-document-text',
            'notes' => 'Landing pages',
        ],
    ]);

    $livewire = Livewire::test(ManageBlueprints::class)
        ->mountTableAction('edit', $blueprint)
        ->assertSuccessful()
        ->instance();

    $schema = $livewire->getMountedTableActionForm();
    throw_unless($schema !== null, RuntimeException::class, 'Blueprint edit must open a form.');

    $visibleStatePaths = visibleFieldStatePaths($schema);
    $countEndingWith = static fn (string $path): int => count(array_filter(
        $visibleStatePaths,
        static fn (string $statePath): bool => str_ends_with($statePath, '.' . $path),
    ));

    expect($countEndingWith('admin.icon'))->toBe(1)
        ->and($countEndingWith('admin.notes'))->toBe(1);
});
