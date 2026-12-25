<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Theme;

use Capell\Core\Models\Theme;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Arr;
use Override;

/**
 * Draws nothing. Puts the stored settings that the form around it does not show back into what the form saves,
 * because a save replaces a theme's whole `meta` and `admin`. It comes last, so that every field has given its value.
 */
final class KeepsUnshownValues extends Component
{
    private const array ATTRIBUTES = ['meta', 'meta_extra', 'admin'];

    public static function make(): self
    {
        $component = resolve(self::class);
        $component->configure();

        return $component->hidden();
    }

    /** @param  array<string, mixed>  $state */
    #[Override]
    public function dehydrateState(array &$state, bool $isDehydrated = true): void
    {
        $theme = $this->getRecord();

        if (! $isDehydrated || ! $theme instanceof Theme || ! $theme->exists) {
            return;
        }

        $schema = $this->getContainer();
        $statePath = (string) $schema->getStatePath();
        $prefix = $statePath === '' ? '' : $statePath . '.';
        $submitted = $statePath === '' ? $state : data_get($state, $statePath);

        if (! is_array($submitted)) {
            return;
        }

        $kept = $this->storedValues($theme, $submitted);

        foreach ($schema->getFlatFields() as $field) {
            if ($this->decidesItsValue($field)) {
                Arr::forget($kept, substr((string) $field->getStatePath(), strlen($prefix)));
            }
        }

        foreach ($kept as $attribute => $values) {
            data_set($state, $prefix . $attribute, $this->withKept($submitted[$attribute], $values));
        }
    }

    /**
     * Only what this save would replace: an attribute the form leaves out stays as it is by itself.
     *
     * @param  array<string, mixed>  $submitted
     * @return array<string, array<array-key, mixed>>
     */
    private function storedValues(Theme $theme, array $submitted): array
    {
        $stored = [];

        foreach (self::ATTRIBUTES as $attribute) {
            $values = $theme->getAttribute($attribute);

            if (is_array($values) && is_array($submitted[$attribute] ?? null)) {
                $stored[$attribute] = $values;
            }
        }

        return $stored;
    }

    /** A field that is shown and saved, or that the person left empty; not one they can only read. */
    private function decidesItsValue(Field $field): bool
    {
        return ! $field->isDisabled() && ($field->isDehydrated() || blank($field->getState()));
    }

    /**
     * @param  array<array-key, mixed>  $submitted
     * @param  array<array-key, mixed>  $kept
     * @return array<array-key, mixed>
     */
    private function withKept(array $submitted, array $kept): array
    {
        foreach ($kept as $key => $value) {
            if (! array_key_exists($key, $submitted)) {
                $submitted[$key] = $value;
            } elseif (is_array($value) && is_array($submitted[$key]) && ! array_is_list($value)) {
                $submitted[$key] = $this->withKept($submitted[$key], $value);
            }
        }

        return $submitted;
    }
}
