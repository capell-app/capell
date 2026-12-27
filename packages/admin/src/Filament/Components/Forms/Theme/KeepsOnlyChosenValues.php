<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Theme;

use BackedEnum;
use Capell\Admin\Actions\Themes\ResolveChosenThemeLookAction;
use Capell\Admin\Actions\Themes\ResolveThemeDefinitionsAction;
use Capell\Admin\Actions\Themes\ResolveThemeEditorStateAction;
use Capell\Admin\Actions\Themes\ResolveThemeOwnLookAction;
use Capell\Admin\Actions\Themes\SaveChosenThemeLookAction;
use Capell\Core\Models\Theme;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Override;

/**
 * Draws nothing. The theme form fills in what the theme has by itself, so that a person sees what visitors see. This
 * takes everything nobody chose out of what the form saves. It comes last, after the stored values were put back.
 * What is stored for a value nobody touched stays as it is, so a save changes nothing else for visitors.
 */
final class KeepsOnlyChosenValues extends Component
{
    public static function addTo(Schema $form): Schema
    {
        $record = $form->getRecord();

        // A copy gets its own values; the theme it is made from stays as it is.
        if (! $record instanceof Theme || ! $record->exists || $form->getOperation() === 'replicate') {
            return $form;
        }

        $component = resolve(self::class);
        $component->configure();
        $component->hidden()
            ->saveRelationshipsWhenHidden()
            ->saveRelationshipsUsing(fn () => $component->saveWhereTheSiteReads());

        return $form->components([...$form->getComponents(withHidden: true), $component]);
    }

    /** @param  array<string, mixed>  $state */
    #[Override]
    public function dehydrateState(array &$state, bool $isDehydrated = true): void
    {
        $theme = $this->getRecord();

        if (! $isDehydrated || ! $theme instanceof Theme || ! $theme->exists) {
            return;
        }

        $statePath = (string) $this->getContainer()->getStatePath();
        $submitted = $statePath === '' ? $state : data_get($state, $statePath);

        if (! is_array($submitted)) {
            return;
        }

        $filled = ResolveThemeEditorStateAction::run($theme);
        $chosen = $this->chosen($theme);
        $touched = $this->touched($theme);

        foreach ($this->offered() as $key) {
            $path = $this->pathOf($key);

            if (! in_array($key, $touched, true)) {
                $kept = data_get($theme->meta, substr($path, strlen('meta.')));

                if ($kept === null) {
                    Arr::forget($submitted, $path);
                } else {
                    Arr::set($submitted, $path, $kept);
                }
            } elseif (! isset($chosen[$key]) || $this->belongsToThePair($theme, $key)) {
                Arr::forget($submitted, $path);
            }
        }

        foreach (['meta' => $filled->metaEditor(), 'admin' => $filled->adminEditor()] as $attribute => $defaults) {
            $editor = data_get($submitted, $attribute . '.editor');

            if (is_array($editor)) {
                $stored = data_get($theme->getAttribute($attribute), 'editor');
                $submitted[$attribute]['editor'] = $this->withoutUnchosen($editor, $defaults, is_array($stored) ? $stored : []);
            }
        }

        foreach (['meta', 'admin'] as $attribute) {
            if (array_key_exists($attribute, $submitted)) {
                data_set($state, ltrim($statePath . '.' . $attribute, '.'), $submitted[$attribute]);
            }
        }
    }

    private function saveWhereTheSiteReads(): void
    {
        $theme = $this->getRecord();

        if ($theme instanceof Theme) {
            $touched = $this->touched($theme);

            SaveChosenThemeLookAction::run($theme, $touched, array_intersect_key($this->chosen($theme), array_flip($touched)));
        }
    }

    /**
     * The values that differ from what the form filled in.
     *
     * @return list<string>
     */
    private function touched(Theme $theme): array
    {
        $filled = ResolveThemeEditorStateAction::run($theme);
        $shown = [...$filled->brand, ...$filled->surface];
        $values = $this->fieldValues();
        $touched = [];

        foreach ($this->offered() as $key) {
            if (strcasecmp($this->text($values[$this->pathOf($key)]), $this->text($shown[$key] ?? null)) !== 0) {
                $touched[] = $key;
            }
        }

        foreach ($touched as $key) {
            if ($this->belongsToThePair($theme, $key)) {
                return array_values(array_unique([...$touched, 'primaryColor', 'accentColor']));
            }
        }

        return $touched;
    }

    /**
     * Foundation takes a primary colour that stands alone on the theme record for the accent as well. These two are
     * kept only in the overrides, so that visitors get both as the form shows them.
     */
    private function belongsToThePair(Theme $theme, string $key): bool
    {
        return in_array($key, ['primaryColor', 'accentColor'], true) && ResolveChosenThemeLookAction::siteReadsTheRecord($theme);
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * What is stored already stays, also when it equals a default.
     *
     * @param  array<array-key, mixed>  $submitted
     * @param  array<array-key, mixed>  $defaults
     * @param  array<array-key, mixed>  $stored
     * @return array<array-key, mixed>
     */
    private function withoutUnchosen(array $submitted, array $defaults, array $stored): array
    {
        foreach ($submitted as $key => $value) {
            $default = $defaults[$key] ?? null;

            // A part from which every value was taken is an empty list by now.
            if (is_array($value) && (! array_is_list($value) || (is_array($default) && ! array_is_list($default)))) {
                $submitted[$key] = $this->withoutUnchosen(
                    $value,
                    is_array($default) ? $default : [],
                    is_array($stored[$key] ?? null) ? $stored[$key] : [],
                );

                if ($submitted[$key] === []) {
                    unset($submitted[$key]);
                }

                continue;
            }

            if ($value === null || (! array_key_exists($key, $stored) && ($value === $default || (blank($value) && blank($default))))) {
                unset($submitted[$key]);
            }
        }

        return $submitted;
    }

    /**
     * The colours, corners and spacing this form shows; it depends on the theme.
     *
     * @return list<string>
     */
    private function offered(): array
    {
        return array_values(array_filter(
            array_keys(ResolveChosenThemeLookAction::PARTS),
            fn (string $key): bool => array_key_exists($this->pathOf($key), $this->fieldValues()),
        ));
    }

    /** @return array<string, string> */
    private function chosen(Theme $theme): array
    {
        $values = $this->fieldValues();
        $preset = $values['meta.editor.preset.active'] ?? null;
        $definitions = ResolveThemeDefinitionsAction::run();
        $own = ResolveThemeOwnLookAction::run($definitions[$theme->key] ?? null, is_string($preset) ? $preset : null, $definitions);
        $chosen = [];

        foreach ($this->offered() as $key) {
            $value = $values[$this->pathOf($key)];

            if (! is_string($value)) {
                continue;
            }

            if ($value === '') {
                continue;
            }

            if (isset(ResolveChosenThemeLookAction::COLOURS[$key])) {
                $value = strtolower($value);

                if ($value === strtolower((string) ($own[$key] ?? ''))) {
                    continue;
                }
            }

            $chosen[$key] = $value;
        }

        return $chosen;
    }

    private function pathOf(string $key): string
    {
        return 'meta.editor.' . ResolveChosenThemeLookAction::PARTS[$key] . '.' . $key;
    }

    /** @return array<string, mixed> */
    private function fieldValues(): array
    {
        $schema = $this->getContainer();
        $statePath = (string) $schema->getStatePath();
        $prefix = $statePath === '' ? '' : $statePath . '.';
        $values = [];

        foreach ($schema->getFlatFields() as $field) {
            $path = substr((string) $field->getStatePath(), strlen($prefix));

            if (str_starts_with($path, 'meta.editor.')) {
                $value = $field->getState();
                $values[$path] = $value instanceof BackedEnum ? $value->value : $value;
            }
        }

        return $values;
    }
}
