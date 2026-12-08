<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Support\HeaderActions\ArrangeHeaderActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Override;

/**
 * Shows one primary header button and puts every other header action in an Actions menu.
 * The actions themselves stay registered as usual, so mounting them by name is unchanged.
 */
trait HasPrimaryHeaderAction
{
    /** @var array<Action|ActionGroup>|null */
    protected ?array $arrangedHeaderActions = null;

    /**
     * @return array<Action|ActionGroup>
     */
    #[Override]
    public function getCachedHeaderActions(): array
    {
        return $this->arrangedHeaderActions ??= ArrangeHeaderActions::run(parent::getCachedHeaderActions(), $this);
    }
}
