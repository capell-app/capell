<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Panels;

use Filament\Panel;
use Filament\PanelRegistry;
use Override;

/** Filament's list of panels, which makes them when somebody first asks for one. */
final class LatePanelRegistry extends PanelRegistry
{
    public function __construct(private readonly LatePanels $late) {}

    #[Override]
    public function getDefault(): Panel
    {
        $this->late->build();

        return parent::getDefault();
    }

    #[Override]
    public function get(?string $id = null, bool $isStrict = true): ?Panel
    {
        $this->late->build();

        return parent::get($id, $isStrict);
    }

    /** @return array<string, Panel> */
    #[Override]
    public function all(): array
    {
        // Filament's own route file asks while the application starts: its routes wait with the panels.
        if (! $this->late->leavesRoutesForLater()) {
            $this->late->build();
        }

        return parent::all();
    }
}
