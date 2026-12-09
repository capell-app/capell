<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts;

use Capell\Admin\Enums\DashboardWidgetSectionEnum;

interface DashboardSettingsContributor
{
    public const string TAG = 'capell.dashboard.settings_contributor';

    /**
     * Return settings keys this contributor provides for dashboard composition.
     * `section` places the widget under Content, Health or Marketing in dashboard
     * settings; it defaults to Content.
     *
     * @return list<array{key: string, label: string, group: string, description?: string, section?: DashboardWidgetSectionEnum}>
     */
    public function settingsKeys(): array;
}
