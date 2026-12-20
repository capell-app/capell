<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Widgets;

use Capell\Admin\Filament\Components\Forms\Presentation\PresentationSettingsSchema;
use Capell\Admin\Support\Widgets\BoundedContentWidgetStateTraversal;
use Capell\Core\Support\Presentation\PresentationPresetRegistry;
use Illuminate\Support\Arr;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The one place the advanced presentation permission is applied to widget
 * settings. Without the permission, advanced values keep what is stored, or are
 * dropped when nothing is stored.
 */
final class EnforceAdvancedContentWidgetSettingsAction
{
    use AsFake;
    use AsObject;

    /** @var list<string> Other paths on a block that the frontend reads resource settings from. */
    private const array ALTERNATIVE_RESOURCE_PATHS = ['meta.resources', 'resources'];

    /**
     * @param  array<array-key, mixed>  $storedContent  Content as persisted, never as posted.
     * @param  array<array-key, mixed>  $submittedContent
     * @return array<array-key, mixed>
     */
    public function handle(array $storedContent, array $submittedContent): array
    {
        if (PresentationSettingsSchema::canViewAdvanced()) {
            return $submittedContent;
        }

        $identified = [];
        $unidentified = [];

        $this->traverse($storedContent, function (array $block) use (&$identified, &$unidentified): array {
            $identity = Arr::get($block, 'data.__capell.instance_id');

            if (is_string($identity) && ! isset($identified[$identity])) {
                $identified[$identity] = $block;
            } else {
                $unidentified[$block['type']][] = $block;
            }

            return $block;
        });

        return $this->traverse($submittedContent, function (array $block) use (&$identified, &$unidentified): array {
            $identity = Arr::get($block, 'data.__capell.instance_id');

            if (is_string($identity) && isset($identified[$identity])) {
                $stored = $identified[$identity];
                unset($identified[$identity]);
            } else {
                // Widgets stored before they had identifiers pair by type, in order.
                $stored = isset($unidentified[$block['type']])
                    ? (array_shift($unidentified[$block['type']]) ?? [])
                    : [];
            }

            return $this->block($stored, $block);
        });
    }

    /**
     * @param  array<array-key, mixed>  $storedSettings
     * @param  array<array-key, mixed>  $submittedSettings
     * @return array<array-key, mixed>
     */
    public function settings(array $storedSettings, array $submittedSettings): array
    {
        if (PresentationSettingsSchema::canViewAdvanced()) {
            return $submittedSettings;
        }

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
     * @param  array<array-key, mixed>  $content
     * @param  callable(array<array-key, mixed>): array<array-key, mixed>  $visit
     * @return array<array-key, mixed>
     */
    private function traverse(array $content, callable $visit): array
    {
        // Unregistered widget types are descended into as well: their state is posted too.
        return BoundedContentWidgetStateTraversal::transform(
            $content,
            static fn (array $node): array => is_string($node['type'] ?? null) && array_key_exists('data', $node)
                ? $visit($node)
                : $node,
            static fn (array $node): bool => true,
        );
    }

    /**
     * @param  array<array-key, mixed>  $stored
     * @param  array<array-key, mixed>  $block
     * @return array<array-key, mixed>
     */
    private function block(array $stored, array $block): array
    {
        foreach (['data.__capell', '__capell'] as $path) {
            $storedSettings = Arr::get($stored, $path);
            $storedSettings = is_array($storedSettings) ? $storedSettings : [];
            $submitted = Arr::get($block, $path);
            $settings = $this->settings($storedSettings, is_array($submitted) ? $submitted : []);

            foreach (['presentation', 'resources'] as $key) {
                if (in_array($settings[$key] ?? null, [null, []], true)) {
                    unset($settings[$key]);
                }
            }

            if ($settings === []) {
                Arr::forget($block, $path);
            } else {
                Arr::set($block, $path, $settings);
            }
        }

        foreach (self::ALTERNATIVE_RESOURCE_PATHS as $path) {
            if (Arr::has($stored, $path)) {
                Arr::set($block, $path, Arr::get($stored, $path));
            } elseif (Arr::has($block, $path)) {
                Arr::forget($block, $path);

                if (($block['meta'] ?? null) === []) {
                    unset($block['meta']);
                }
            }
        }

        return $block;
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

        foreach (PresentationSettingsSchema::advancedFieldNames() as $field) {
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
