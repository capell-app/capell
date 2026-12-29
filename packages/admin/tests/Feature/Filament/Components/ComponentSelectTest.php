<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\ComponentSelect;
use Capell\Admin\Tests\Fixtures\Livewire;
use Capell\Core\Facades\CapellCore;
use Filament\Schemas\Schema;

/** @param array<string, mixed> $state */
function mountedComponentSelect(ComponentSelect $component, array $state = []): ComponentSelect
{
    $mountedComponent = Schema::make(Livewire::make()->data($state))
        ->statePath('data')
        ->components([$component])
        ->getComponents()[0];

    assert($mountedComponent instanceof ComponentSelect);

    return $mountedComponent;
}

it('adds an explicit create component suffix action', function (): void {
    $component = mountedComponentSelect(
        ComponentSelect::make('component')
            ->setupType('Page')
            ->withCreateComponentAction(),
    );

    $action = $component->getSuffixActions()['createComponent'];

    expect($action->getName())->toBe('createComponent')
        ->and($action->isDisabled())->toBeFalse();
});

it('shows source flow hint for selected components', function (): void {
    CapellCore::shouldReceive('getComponents')
        ->withNoArgs()
        ->andReturn([
            'page' => ['Hero' => 'capell-page.hero'],
        ]);
    CapellCore::shouldReceive('getComponentCachePath')
        ->andReturn(base_path('bootstrap/cache/capell-components.php'));

    $selected = mountedComponentSelect(
        ComponentSelect::make('component')
            ->withSourceFlow(),
        ['component' => 'capell-page.hero'],
    );
    $blank = mountedComponentSelect(
        ComponentSelect::make('component')
            ->withSourceFlow(),
    );

    expect($selected->getHintIcon())->not->toBeNull()
        ->and($selected->getHintIconTooltip())->toContain('hero')
        ->and($blank->getHintIcon())->toBeNull();
});
