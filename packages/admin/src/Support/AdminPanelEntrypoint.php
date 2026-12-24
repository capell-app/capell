<?php

declare(strict_types=1);

namespace Capell\Admin\Support;

use Capell\Core\Enums\Install\InstallMode;
use Filament\Facades\Filament;
use Filament\Panel;

final class AdminPanelEntrypoint
{
    /** The id of the panel a full install creates. */
    public const string PANEL = 'admin';

    private const string EMBEDDED_PANEL = 'capell-admin.embedded-panel';

    /**
     * Capell is being added to this panel. Packages register their admin routes while it is still being built,
     * before Filament lists it. The first panel serves Capell's own routes.
     */
    public static function embedIn(Panel $panel): void
    {
        if (! app()->bound(self::EMBEDDED_PANEL)) {
            app()->instance(self::EMBEDDED_PANEL, $panel);
        }
    }

    /**
     * The id of the panel serving Capell's own admin routes: the configured one, or in an embedded install the
     * application's panel that Capell was added to. Filament builds its panels here, so ask only once every
     * provider has registered.
     */
    public static function panel(): string
    {
        $configured = config('capell-admin.panel.id');
        if ((is_string($configured) || is_int($configured)) && $configured !== '') {
            return (string) $configured;
        }

        if (! InstallMode::isEmbedded()) {
            return self::PANEL;
        }

        if (! app()->bound(self::EMBEDDED_PANEL)) {
            Filament::getPanels();
        }

        return app()->bound(self::EMBEDDED_PANEL) ? resolve(self::EMBEDDED_PANEL)->getId() : self::PANEL;
    }

    /**
     * The path of the panel with Capell's screens, for a link to one of them. In an embedded install that is where the
     * application put its own panel. Like panel(), ask only once every provider has registered.
     */
    public static function panelPath(): string
    {
        if (! InstallMode::isEmbedded()) {
            return self::path();
        }

        self::panel();

        return app()->bound(self::EMBEDDED_PANEL) ? trim((string) resolve(self::EMBEDDED_PANEL)->getPath(), '/') : self::path();
    }

    public static function domain(): ?string
    {
        $domain = config('capell-admin.domain');

        if (! is_string($domain)) {
            return null;
        }

        $domain = trim($domain);

        return $domain === '' ? null : $domain;
    }

    public static function path(): string
    {
        $path = config('capell-admin.path', 'admin');

        if (! is_string($path)) {
            return 'admin';
        }

        $path = trim($path, '/');

        if ($path === '' && self::domain() !== null) {
            return '';
        }

        return $path === '' ? 'admin' : $path;
    }
}
