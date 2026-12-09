<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Schemas;

use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Wizard;

/**
 * Tells whether a section already sits inside a card, so it can drop its own card
 * and the form never shows cards inside cards.
 */
final class SectionNesting
{
    public static function sitsInsideCard(Component $component): bool
    {
        $ancestor = self::parentOf($component);

        while ($ancestor instanceof Component) {
            if (self::drawsCard($ancestor)) {
                return true;
            }

            $ancestor = self::parentOf($ancestor);
        }

        return false;
    }

    /**
     * A component that is not yet placed in a schema has no container, and so no parent.
     */
    private static function parentOf(Component $component): ?Component
    {
        if (! $component->hasContainer()) {
            return null;
        }

        return $component->getContainer()->getParentComponent();
    }

    private static function drawsCard(Component $component): bool
    {
        if ($component instanceof Repeater || $component instanceof Builder) {
            return true;
        }

        if ($component instanceof Section || $component instanceof Tabs || $component instanceof Wizard) {
            return $component->isContained();
        }

        return false;
    }
}
