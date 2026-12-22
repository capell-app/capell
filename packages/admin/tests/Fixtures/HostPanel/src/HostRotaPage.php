<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Filament\Pages\Page;
use Override;

/** One of the host's own pages. It says nothing about the menu, so it reads the flag every Filament page shares. */
final class HostRotaPage extends Page
{
    public const string LABEL = 'Staff rota';

    protected string $view = 'capell-admin::components.pages.recovery-center-stub';

    #[Override]
    public static function getNavigationLabel(): string
    {
        return self::LABEL;
    }

    #[Override]
    public static function getNavigationUrl(): string
    {
        return '/admin/staff-rota';
    }
}
