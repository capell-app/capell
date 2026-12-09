<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Filament\Settings\Schemas\DashboardSettingsSchema;
use Capell\Admin\Settings\AdminSettings;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class NormalizeDashboardFilamentWidgetSettingsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function handle(array $settings, ?DashboardEnum $dashboard = null): array
    {
        $layout = $settings['widget_layout'] ?? null;

        if (is_string($layout)) {
            $decodedLayout = json_decode($layout, true);
            $layout = is_array($decodedLayout) ? $decodedLayout : null;
        }

        if (! is_array($layout)) {
            return $settings;
        }

        $layout = $this->flattenSections($layout);

        $adminSettings = AdminSettings::instance();
        $enabledWidgets = $dashboard instanceof DashboardEnum ? $adminSettings->enabled_widgets : [];
        $widgetOrder = $dashboard instanceof DashboardEnum ? $adminSettings->widget_order : [];

        $configuredKeys = collect(DashboardSettingsSchema::allContributedKeys($dashboard))
            ->pluck('key')
            ->filter(fn (mixed $settingsKey): bool => is_string($settingsKey) && $settingsKey !== '')
            ->values()
            ->all();

        foreach ($configuredKeys as $settingsKey) {
            $enabledWidgets[$settingsKey] = false;
        }

        foreach (array_values($layout) as $layoutIndex => $layoutItem) {
            if (! is_array($layoutItem)) {
                continue;
            }

            if (! isset($layoutItem['key'])) {
                continue;
            }

            if (! is_string($layoutItem['key'])) {
                continue;
            }

            if ($layoutItem['key'] === '') {
                continue;
            }

            $settingsKey = $layoutItem['key'];
            $enabledWidgets[$settingsKey] = ($layoutItem['enabled'] ?? true) === true;

            // A pinned widget's place comes from the widget itself, so settings stores only whether it shows.
            if (($layoutItem['pinned'] ?? false) !== true) {
                $widgetOrder[$settingsKey] = $this->normaliseWidgetOrder($layoutItem['order'] ?? $layoutIndex + 1);
            }
        }

        $settings['enabled_widgets'] = $enabledWidgets;
        $settings['widget_order'] = $widgetOrder;
        unset($settings['widget_layout']);

        return $settings;
    }

    /**
     * Settings saves one list per section, plus the pinned widgets; the dashboard order
     * runs through the sections in order (Content, Health, Marketing). A flat list is kept as it is.
     *
     * @param  array<mixed>  $layout
     * @return array<mixed>
     */
    private function flattenSections(array $layout): array
    {
        $sectionKeys = array_map(fn (DashboardWidgetSectionEnum $section): string => $section->value, DashboardWidgetSectionEnum::cases());

        if (array_is_list($layout) || array_diff(array_keys($layout), [...$sectionKeys, 'pinned']) !== []) {
            return $layout;
        }

        $flattened = [];

        foreach (is_array($layout['pinned'] ?? null) ? array_values($layout['pinned']) : [] as $item) {
            $flattened[] = is_array($item) ? [...$item, 'pinned' => true] : $item;
        }

        $pinnedCount = count($flattened);

        foreach ($sectionKeys as $sectionKey) {
            $items = $layout[$sectionKey] ?? [];

            foreach (is_array($items) ? array_values($items) : [] as $item) {
                if (is_array($item)) {
                    $item['order'] = count($flattened) - $pinnedCount + 1;
                }

                $flattened[] = $item;
            }
        }

        return $flattened;
    }

    private function normaliseWidgetOrder(mixed $order): int
    {
        return max(0, (int) $order);
    }
}
