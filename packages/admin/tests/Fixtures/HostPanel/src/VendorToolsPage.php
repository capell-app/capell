<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Filament\Pages\Page;
use Override;

/** A package's plain page from outside Capell. Like the host's own page, it reads the flag every page shares. */
class VendorToolsPage extends Page
{
    protected string $view = 'capell-admin::components.pages.recovery-center-stub';

    #[Override]
    public static function getNavigationLabel(): string
    {
        return str(class_basename(static::class))->headline()->toString();
    }

    #[Override]
    public static function getNavigationUrl(): string
    {
        return '/admin/' . str(class_basename(static::class))->kebab();
    }
}
