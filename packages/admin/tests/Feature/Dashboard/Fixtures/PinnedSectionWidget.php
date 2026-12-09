<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard\Fixtures;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Filament\Widgets\Widget;

/** A widget that pins itself to the top of the dashboard with an explicit negative sort. */
final class PinnedSectionWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;

    /** @var array<int, string> */
    protected static array $rolesConfigKeys = ['super_admin'];

    protected static string $settingsKey = 'widget_pinned_section';

    protected static ?int $sort = -5;

    /** @var view-string */
    protected string $view = 'capell-admin::widgets.stub';
}
