<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Filament;

use Capell\Admin\Filament\Components\Forms\FormattedHeadingField;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

/**
 * Gives every rendered field a place in the form's state. A stored translation leaves out what was never
 * filled in, and the browser cannot keep words typed during a request in a field the answer knows nothing of.
 * Only missing places are added; stored metadata and existing form values stay intact.
 */
final class RenderedStateBindings
{
    public static function complete(Schema $schema): void
    {
        foreach ($schema->getComponents(withActions: false) as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            // Nobody types in the field that holds the formatted heading, and an empty value there means Remove.
            if ($component instanceof FormattedHeadingField) {
                continue;
            }

            $statePath = $component->getStatePath();
            if (filled($statePath) && ! Arr::has((array) $component->getLivewire(), $statePath)) {
                $component->state(null);
            }

            // Scalar editors have no item state to traverse. A content-mode change
            // may leave the previous Builder mounted until the schema is rebuilt.
            if ($component instanceof Field && ! is_array($component->getRawState())) {
                continue;
            }

            foreach ($component->getChildSchemas() as $childSchema) {
                self::complete($childSchema);
            }
        }
    }

    /**
     * The stored state in the shape the browser sent it. A save puts keys in another order, turns an empty
     * field into null and trims a space, and the browser then replaces the whole field, along with the words
     * typed while the save ran. A value that really changed is the stored one.
     */
    public static function inTypedShape(mixed $typed, mixed $stored): mixed
    {
        if (is_string($typed) && ($stored === null || is_string($stored))) {
            return trim($typed) === (string) $stored ? $typed : $stored;
        }

        if (! is_array($typed) || ! is_array($stored) || array_is_list($stored)) {
            return $stored;
        }

        $kept = [];
        foreach ($typed as $key => $value) {
            if (array_key_exists($key, $stored)) {
                $kept[$key] = self::inTypedShape($value, $stored[$key]);
            } elseif (blank($value) && ! is_array($value)) {
                $kept[$key] = $value;
            }
        }

        return $kept + $stored;
    }
}
