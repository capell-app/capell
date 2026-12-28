<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Core\Support\Content\PageHeading;
use Filament\Forms\Components\Hidden;
use Illuminate\Support\Arr;
use Override;

/**
 * Holds the formatted heading of {@see FormattedHeading} in the form. A record without one gets no empty value for it,
 * neither in the form nor in what is saved. An empty value is there only after Remove, which is how that reaches the record.
 */
final class FormattedHeadingField extends Hidden
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->rules(['nullable', 'string', 'max:' . PageHeading::MAX_LENGTH])
            ->dehydrateStateUsing(static fn (mixed $state): ?string => PageHeading::clean($state));
    }

    /** @param  array<string, mixed> | null  $hydratedDefaultState */
    #[Override]
    public function hydrateDefaultState(?array &$hydratedDefaultState): void {}

    #[Override]
    public function fillStateWithNull(): void {}

    /** @param  array<string, mixed>  $state */
    #[Override]
    public function dehydrateState(array &$state, bool $isDehydrated = true): void
    {
        if (Arr::has($state, (string) $this->getStatePath())) {
            parent::dehydrateState($state, $isDehydrated);
        }
    }
}
