<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Admin\Tests\Support\SeveralAddressesPanelProvider;
use Capell\Tests\Fixtures\Models\User;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Override;

/** `capell:user` where the admin has more than one web address, or where the panel has no page for a link. */
final class SignInCommandOnOtherPanelsTest extends AdminTestCase
{
    public function test_an_admin_with_several_addresses_gives_a_link_at_the_address_of_the_site(): void
    {
        config()->set('app.url', 'https://two.example.test');
        $this->createUserWithRole('super_admin', ['email' => 'operator@example.test']);

        $exitCode = $this->signIn(['email' => 'operator@example.test']);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('two.example.test/admin/sign-in-link?', Artisan::output());
    }

    public function test_a_panel_without_a_page_for_links_is_explained_and_no_account_is_made(): void
    {
        resolve(PanelRegistry::class)->register(Panel::make()->id('shop')->path('shop'));
        config()->set('capell-admin.panel.id', 'shop');

        $exitCode = $this->signIn(['email' => 'nobody-yet@example.test', '--create' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            (string) __('capell-admin::login_links.command.own_sign_in'),
            (string) preg_replace('/\s+/', ' ', Artisan::output()),
        );
        $this->assertFalse(User::query()->where('email', 'nobody-yet@example.test')->exists());
        $this->assertSame(0, DB::table(AdminLoginLinks::table())->count());
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values(array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class ? SeveralAddressesPanelProvider::class : $provider,
            parent::getPackageProviders($app),
        ));
    }

    /** @param  array<string, mixed>  $arguments */
    private function signIn(array $arguments): int
    {
        // Filament picks an address by itself in a test run, and nowhere else on the command line.
        app()->detectEnvironment(static fn (): string => 'local');

        return Artisan::call('capell:user', $arguments);
    }
}
