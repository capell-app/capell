<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use BackedEnum;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Override;

/**
 * Draws nothing. Puts the stored settings that the form around it does not show back into what the form saves,
 * because a save replaces a record's whole `meta` and `admin`. It comes last, so that every field has given its value.
 */
final class KeepsUnshownValues extends Component
{
    private const array ATTRIBUTES = ['meta', 'meta_extra', 'admin'];

    /** @var array<string, list<string>> */
    private array $letGoWhenChanged = [];

    /**
     * Gives the form of a stored record this part. A form for a new record has nothing to keep.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, list<string>>  $letGoWhenChanged  Stored values that belong to the old value of an attribute, by that attribute.
     */
    public static function addTo(Schema $form, string $model, array $letGoWhenChanged = []): Schema
    {
        $record = $form->getRecord();

        if (! $record instanceof $model || ! $record->exists) {
            return $form;
        }

        return $form->components([...$form->getComponents(withHidden: true), self::make($letGoWhenChanged)]);
    }

    /** @param  array<string, list<string>>  $letGoWhenChanged */
    public static function make(array $letGoWhenChanged = []): self
    {
        $component = resolve(self::class);
        $component->letGoWhenChanged = $letGoWhenChanged;
        $component->configure();

        return $component->hidden();
    }

    /** @param  array<string, mixed>  $state */
    #[Override]
    public function dehydrateState(array &$state, bool $isDehydrated = true): void
    {
        $record = $this->getRecord();

        if (! $isDehydrated || ! $record instanceof Model || ! $record->exists) {
            return;
        }

        $schema = $this->getContainer();
        $statePath = (string) $schema->getStatePath();
        $prefix = $statePath === '' ? '' : $statePath . '.';
        $submitted = $statePath === '' ? $state : data_get($state, $statePath);

        if (! is_array($submitted)) {
            return;
        }

        $letGo = $this->valuesToLetGo($record, $submitted);

        foreach ($letGo as $path) {
            // The form may send nothing of this attribute, and then the save would leave the old value where it is.
            $submitted[Str::before($path, '.')] ??= [];
        }

        $kept = $this->storedValues($record, $submitted);

        foreach ($schema->getFlatFields() as $field) {
            if ($this->decidesItsValue($field)) {
                Arr::forget($kept, substr((string) $field->getStatePath(), strlen($prefix)));
            }
        }

        Arr::forget($kept, $letGo);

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
    private function storedValues(Model $record, array $submitted): array
    {
        $stored = [];

        foreach (self::ATTRIBUTES as $attribute) {
            if (! is_array($submitted[$attribute] ?? null)) {
                continue;
            }

            $values = $record->getAttribute($attribute);

            if (is_array($values)) {
                $stored[$attribute] = $values;
            }
        }

        return $stored;
    }

    /**
     * A field that is shown and saved, or that the person left empty; not one they can only read, and not an
     * upload box, which looks empty while its picture is in the media library.
     */
    private function decidesItsValue(Field $field): bool
    {
        if ($field instanceof BaseFileUpload && ! $field->isDehydrated()) {
            return false;
        }

        return ! $field->isDisabled() && ($field->isDehydrated() || blank($field->getState()));
    }

    /**
     * @param  array<string, mixed>  $submitted
     * @return list<string>
     */
    private function valuesToLetGo(Model $record, array $submitted): array
    {
        $paths = [];

        foreach ($this->letGoWhenChanged as $attribute => $belonging) {
            $value = $submitted[$attribute] ?? null;
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if ($value !== null && $value !== $record->getRawOriginal($attribute)) {
                $paths = [...$paths, ...$belonging];
            }
        }

        return $paths;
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
