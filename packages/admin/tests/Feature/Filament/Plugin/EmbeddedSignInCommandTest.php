<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\Models\HostMember;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Tests\Support\HostPanelTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** An application's own panel has its own sign-in, and no page that one of Capell's links could open. */
final class EmbeddedSignInCommandTest extends HostPanelTestCase
{
    public function test_the_command_sends_an_existing_person_to_the_applications_own_sign_in(): void
    {
        $exitCode = Artisan::call('capell:user', ['email' => $this->owner()->email]);

        $this->assertTheCommandExplainsItself($exitCode);
    }

    public function test_the_command_leaves_no_account_behind_that_could_not_sign_in(): void
    {
        $exitCode = Artisan::call('capell:user', ['email' => 'nobody-yet@example.test', '--create' => true]);

        $this->assertTheCommandExplainsItself($exitCode);
        $this->assertFalse(HostMember::query()->where('email', 'nobody-yet@example.test')->exists());
    }

    private function assertTheCommandExplainsItself(int $exitCode): void
    {
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString((string) __('capell-admin::login_links.command.own_sign_in'), $output);
        $this->assertStringNotContainsString('http', $output);
        $this->assertSame(0, DB::table(AdminLoginLinks::table())->count());
    }
}
