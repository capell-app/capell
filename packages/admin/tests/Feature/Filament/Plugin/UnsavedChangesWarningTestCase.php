<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\HostPanelProvider;
use Acme\HostPanel\HostUserResource;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Config\Repository;
use Override;

/**
 * An application's own panel that adds Capell and has no unsaved changes alerts of its own: Capell's
 * screens ask before typed work is lost, and the application's screens keep the panel's setting.
 */
abstract class UnsavedChangesWarningTestCase extends AdminTestCase
{
    protected const string QUESTION = 'setUpFilamentUnsavedDataChangesAlert';

    protected static bool $embedded = false;

    /** Whether the application turned the alerts on for its whole panel itself. */
    protected static bool $hostAlerts = false;

    public function test_capell_edit_create_and_settings_screens_ask_before_leaving(): void
    {
        $this->signIn();
        $page = Page::factory()->withTranslations()->createOne();
        $site = Site::query()->firstOrFail();
        $layout = Layout::factory()->createOne();

        foreach ([
            PageResource::getUrl('create', panel: 'backoffice'),
            PageResource::getUrl('edit', ['record' => $page], panel: 'backoffice'),
            SiteResource::getUrl('create', panel: 'backoffice'),
            SiteResource::getUrl('edit', ['record' => $site], panel: 'backoffice'),
            LayoutResource::getUrl('create', panel: 'backoffice'),
            LayoutResource::getUrl('edit', ['record' => $layout], panel: 'backoffice'),
            SettingsPage::getUrl(panel: 'backoffice'),
        ] as $url) {
            $this->get($url)->assertOk()->assertSee(self::QUESTION, false);
        }
    }

    public function test_the_application_screens_keep_the_panel_setting(): void
    {
        $this->signIn();

        $this->get(HostUserResource::getUrl('index', panel: 'backoffice'))->assertOk();

        $this->assertSame(static::$hostAlerts, $this->hostPanel()->hasUnsavedChangesAlerts());
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values(array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class ? HostPanelProvider::class : $provider,
            parent::getPackageProviders($app),
        ));
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        HostPanelProvider::$embedded = static::$embedded;
        HostPanelProvider::$unsavedChangesAlerts = static::$hostAlerts;
        $app->make(Repository::class)->set('capell.install.mode', static::$embedded ? 'embedded' : 'standalone');

        parent::getEnvironmentSetUp($app);
    }

    protected function signIn(): void
    {
        $this->actingAsAdmin();
        Site::factory()->createOne();
    }

    protected function hostPanel(): Panel
    {
        $panel = Filament::getPanel('backoffice');
        $this->assertInstanceOf(Panel::class, $panel);

        return $panel;
    }
}
