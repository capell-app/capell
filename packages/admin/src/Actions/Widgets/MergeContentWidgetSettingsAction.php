<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Widgets;

use Capell\Admin\Filament\Components\Forms\Presentation\PresentationSettingsSchema;
use Capell\Core\Support\Presentation\PresentationPresetRegistry;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class MergeContentWidgetSettingsAction
{
    use AsFake;
    use AsObject;

    /** @var list<string> */
    private const array OWNED_SETTINGS = ['interactions', 'presentation', 'resources'];

    /** @var list<string> */
    private const array ADVANCED_PRESENTATION_FIELDS = [
        'connection_requirement',
        'custom_width',
        'device_visibility',
        'max_viewport_width',
        'min_viewport_width',
    ];

    /**
     * @param  array<string, mixed>  $widgetData
     * @param  array<string, mixed>  $submittedSettings
     * @return array<string, mixed>
     */
    public function handle(array $widgetData, array $submittedSettings): array
    {
        $capellState = is_array($widgetData['__capell'] ?? null)
            ? $widgetData['__capell']
            : [];

        if (! PresentationSettingsSchema::canViewAdvanced()) {
            $submittedSettings = $this->withoutAdvancedChanges($capellState, $submittedSettings);
        }

        foreach (self::OWNED_SETTINGS as $settingsKey) {
            unset($capellState[$settingsKey]);

            $settings = $submittedSettings[$settingsKey] ?? null;

            if (! is_array($settings)) {
                continue;
            }

            $settings = PruneBlankWidgetSettingsAction::run($settings);

            if ($settings !== []) {
                $capellState[$settingsKey] = $settings;
            }
        }

        if ($capellState === []) {
            unset($widgetData['__capell']);

            return $widgetData;
        }

        $widgetData['__capell'] = $capellState;

        return $widgetData;
    }

    /**
     * @param  array<array-key, mixed>  $storedSettings
     * @param  array<string, mixed>  $submittedSettings
     * @return array<string, mixed>
     */
    private function withoutAdvancedChanges(array $storedSettings, array $submittedSettings): array
    {
        $submittedSettings['resources'] = $storedSettings['resources'] ?? null;
        $submittedSettings['presentation'] = $this->presentationWithoutAdvancedChanges(
            $storedSettings['presentation'] ?? null,
            $submittedSettings['presentation'] ?? null,
        );

        $interactions = $submittedSettings['interactions'] ?? null;

        if (! is_array($interactions)) {
            return $submittedSettings;
        }

        $storedInteractions = is_array($storedSettings['interactions'] ?? null)
            ? array_values($storedSettings['interactions'])
            : [];
        $interactions = array_values($interactions);
        $matches = $this->matchInteractions($storedInteractions, $interactions);

        foreach ($interactions as $index => $interaction) {
            if (! is_array($interaction)) {
                continue;
            }

            $stored = isset($matches[$index]) ? $storedInteractions[$matches[$index]] : null;
            $presentation = $this->presentationWithoutAdvancedChanges(
                is_array($stored) ? ($stored['presentation'] ?? null) : null,
                $interaction['presentation'] ?? null,
            );

            unset($interaction['presentation']);

            if ($presentation !== []) {
                $interaction['presentation'] = $presentation;
            }

            $interactions[$index] = $interaction;
        }

        $submittedSettings['interactions'] = $interactions;

        return $submittedSettings;
    }

    /**
     * Interactions carry no identifier, so pair them by label and target first,
     * then by position when none were added or removed (a rename).
     *
     * @param  list<mixed>  $stored
     * @param  list<mixed>  $submitted
     * @return array<int, int> Stored index keyed by submitted index.
     */
    private function matchInteractions(array $stored, array $submitted): array
    {
        $identity = static fn (mixed $interaction): ?array => is_array($interaction)
            ? [$interaction['label'] ?? null, $interaction['target_type'] ?? null]
            : null;

        $matches = [];

        foreach ($submitted as $index => $interaction) {
            foreach ($stored as $storedIndex => $candidate) {
                if (! in_array($storedIndex, $matches, true) && $identity($candidate) === $identity($interaction)) {
                    $matches[$index] = $storedIndex;

                    break;
                }
            }
        }

        if (count($stored) !== count($submitted)) {
            return $matches;
        }

        foreach (array_keys($submitted) as $index) {
            if (! isset($matches[$index]) && ! in_array($index, $matches, true)) {
                $matches[$index] = $index;
            }
        }

        return $matches;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function presentationWithoutAdvancedChanges(mixed $stored, mixed $submitted): array
    {
        $stored = is_array($stored) ? $stored : [];
        $presentation = is_array($submitted) ? $submitted : [];

        foreach (self::ADVANCED_PRESENTATION_FIELDS as $field) {
            unset($presentation[$field]);

            if (array_key_exists($field, $stored)) {
                $presentation[$field] = $stored[$field];
            }
        }

        $preset = $presentation['presentation_preset'] ?? null;

        $storedPreset = $stored['presentation_preset'] ?? null;

        // An advanced preset is not one of this user's options, so a blank value means unchanged.
        if ($this->isAdvancedPreset($preset) || (blank($preset) && $this->isAdvancedPreset($storedPreset))) {
            unset($presentation['presentation_preset']);

            if (array_key_exists('presentation_preset', $stored)) {
                $presentation['presentation_preset'] = $storedPreset;
            }
        }

        return $presentation;
    }

    private function isAdvancedPreset(mixed $preset): bool
    {
        return is_string($preset)
            && resolve(PresentationPresetRegistry::class)->get($preset)?->advanced === true;
    }
}
