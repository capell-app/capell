<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Settings\Schemas\DashboardSettingsSchema;
use Capell\Admin\Settings\AdminSettings;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class RestoreMainDashboardLayoutAction
{
    use AsFake;
    use AsObject;

    /**
     * The default layout as dashboard settings shows it: the pinned widgets, then one list per section.
     *
     * @return array<string, list<array{key: string, enabled: bool, order: int}>>
     */
    public function handle(): array
    {
        $order = AdminSettings::defaultWidgetOrder();
        $enabled = [...array_keys($order), ...CapellAdmin::getDefaultEnabledOverviewStatKeys()];
        $widgets = collect(DashboardSettingsSchema::allContributedKeys(DashboardEnum::Main))
            ->sortBy(fn (array $widget, int $index): string => sprintf('%020d-%020d', $order[$widget['key']] ?? 999, $index));

        $item = fn (array $widget): array => [
            'key' => $widget['key'],
            'enabled' => in_array($widget['key'], $enabled, true),
            'order' => $order[$widget['key']] ?? 999,
        ];
        $layout = ['pinned' => array_values($widgets->filter(fn (array $widget): bool => $widget['pinned'])->map($item)->all())];

        foreach (DashboardWidgetSectionEnum::cases() as $section) {
            $layout[$section->value] = array_values($widgets
                ->filter(fn (array $widget): bool => ! $widget['pinned'] && $widget['section'] === $section)
                ->map(fn (array $widget): array => [
                    'key' => $widget['key'],
                    'enabled' => in_array($widget['key'], $enabled, true),
                    'order' => $order[$widget['key']] ?? 999,
                ])
                ->all());
        }

        return $layout;
    }
}
