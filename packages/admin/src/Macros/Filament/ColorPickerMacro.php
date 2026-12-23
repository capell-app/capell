<?php

declare(strict_types=1);

namespace Capell\Admin\Macros\Filament;

use Capell\Core\Actions\ColorTypeDetectorAction;
use Closure;
use Filament\Forms\Components\ColorPicker;
use InvalidArgumentException;

/**
 * @mixin ColorPicker
 */
class ColorPickerMacro
{
    /**
     * Auto set the format based on the state value
     *
     * @return Closure(): ColorPicker
     *
     * @return-closure-this ColorPicker
     */
    public function autoFormat(): Closure
    {
        return fn (): ColorPicker => $this
            ->format(function (ColorPicker $component, ?string $state): string {
                if ($state === null) {
                    return 'rgba';
                }

                try {
                    $format = ColorTypeDetectorAction::run($state);
                } catch (InvalidArgumentException) {
                    // The picker still shows a value it does not know, so the form must open for it to be replaced.
                    $format = str_starts_with(strtolower(trim($state)), 'hsl') ? 'hsl' : 'hex';
                }

                return match ($format) {
                    'hex', 'rgba', 'hsl', 'rgb' => $format,
                    default => 'hex',
                };
            });
    }
}
