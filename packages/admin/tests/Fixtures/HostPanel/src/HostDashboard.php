<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Filament\Pages\Dashboard;

/** The host's own dashboard. */
final class HostDashboard extends Dashboard
{
    public const string HEADING = 'Acme operations overview';

    protected static ?string $title = self::HEADING;
}
