<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

/** An application that asks on its whole panel already keeps doing so on its own screens. */
final class HostUnsavedChangesWarningTest extends UnsavedChangesWarningTestCase
{
    protected static bool $hostAlerts = true;
}
