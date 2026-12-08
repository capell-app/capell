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
        $ancestor = $component->getContainer()->getParentComponent();

        while ($ancestor instanceof Component) {
            if (self::drawsCard($ancestor)) {
                return true;
            }

            $ancestor = $ancestor->getContainer()->getParentComponent();
        }

        return false;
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
