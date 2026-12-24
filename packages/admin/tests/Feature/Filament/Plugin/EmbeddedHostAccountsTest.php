<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\HostAccount;
use Acme\HostPanel\HostAccountResource;
use Acme\HostPanel\HostPanelProvider;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Policies\RolePolicy;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\Diagnostics\Checks\HostAccountPolicyCheck;
use Capell\Admin\Support\Permissions\HostAccountPolicies;
use Capell\Admin\Support\Upgrade\RefreshAdminPanelUpgradeTask;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Core\Actions\Diagnostics\BuildDoctorReportAction;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Diagnostics\DoctorCheckOutcome;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Closure;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Mockery;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Override;

/** What a host's own Users and Roles screens answer to, before and after the host has rules for them. */
final class EmbeddedHostAccountsTest extends AdminTestCase
{
    /** An install from an earlier release has no such setting, and its screens were refused until now. */
    public function test_an_install_without_the_setting_keeps_the_hosts_account_screens_closed(): void
    {
        [$administrator, $nobody, $author] = $this->people();

        foreach ([$author, $nobody] as $person) {
            $this->actingAs($person);
            $this->assertFalse(HostAccountResource::canViewAny());
            $this->assertFalse(HostAccountResource::canEdit($administrator));
        }

        $this->actingAs($administrator);
        $this->assertTrue(HostAccountResource::canViewAny());
        $this->assertSaid('Capell keeps your own screens for');

        // The test application gives roles a policy of its own, so this part starts without any.
        $this->assertNotInstanceOf(RolePolicy::class, Gate::getPolicyFor(config('permission.models.role')));
        Gate::swap(new AccessGate($this->app, static fn (): ?Authenticatable => auth()->user()));
        HostAccountPolicies::register();
        $this->assertInstanceOf(RolePolicy::class, Gate::getPolicyFor(config('permission.models.role')));
    }

    #[DefineEnvironment('hostRegistersAPolicyAfterCapell')]
    public function test_a_policy_the_host_registers_decides_instead(): void
    {
        $this->assertTheHostsPolicyDecides();
    }

    /** Laravel finds App\Policies\UserPolicy by its name alone, so nothing registers it. */
    #[DefineEnvironment('hostPolicyIsFoundByName')]
    public function test_a_policy_laravel_finds_by_name_decides_instead(): void
    {
        $this->assertTheHostsPolicyDecides();
    }

    #[DefineEnvironment('hostWantsNoPolicy')]
    public function test_a_host_that_says_it_wants_no_policy_gets_none_and_is_told_what_that_means(): void
    {
        $this->actingAs($this->people()[1]);

        $this->assertTrue(HostAccountResource::canViewAny());
        $this->assertNull(Gate::getPolicyFor(HostAccount::class));
        $this->assertSaid('There is no policy for');
    }

    /** A second panel that adds the plugin without embedded() belongs to the same host. */
    public function test_a_second_panel_gets_no_capell_users_or_roles_screen(): void
    {
        $resources = Panel::make()->id('second')->path('second')->plugin(CapellAdminPlugin::make())->getResources();

        $this->assertNotContains(UserResource::class, $resources);
        $this->assertNotContains(RoleResource::class, $resources);
    }

    protected function hostRegistersAPolicyAfterCapell(Application $app): void
    {
        $this->bootLast($app, static function (): void {
            Gate::policy(HostAccount::class, self::policy());
            Gate::policy(config('permission.models.role'), self::policy());
        });
    }

    protected function hostPolicyIsFoundByName(Application $app): void
    {
        $this->bootLast($app, static fn () => Gate::guessPolicyNamesUsing(static fn (): string => self::policy()));
    }

    protected function hostWantsNoPolicy(Application $app): void
    {
        $app->make(Repository::class)->set(HostAccountPolicies::CONFIG_KEY, false);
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
        HostPanelProvider::$embedded = true;
        $app->make(Repository::class)->set('capell.install.mode', 'embedded');

        parent::getEnvironmentSetUp($app);

        $app->make(Repository::class)->set('auth.providers.users.model', HostAccount::class);
    }

    /** The host's rule in these tests: only the owner manages people. */
    private static function policy(): string
    {
        return (new class
        {
            public function viewAny(HostAccount $user): bool
            {
                return $user->name === 'Owner';
            }
        })::class;
    }

    /** An application's own providers boot after those of the packages it installs. */
    private function bootLast(Application $app, callable $boot): void
    {
        $app->booting(static fn () => $app->register(new class($app, $boot(...)) extends ServiceProvider
        {
            public function __construct(Application $app, private readonly Closure $onBoot)
            {
                parent::__construct($app);
            }

            public function boot(): void
            {
                ($this->onBoot)();
            }
        }));
    }

    /** @return array{HostAccount, HostAccount, HostAccount} an owner who runs every Capell site, somebody with no role, and an Author */
    private function people(): array
    {
        Filament::setCurrentPanel('backoffice');
        [$owner, $nobody, $author] = array_map(
            static fn (string $name): HostAccount => HostAccount::query()->create(['name' => $name, 'email' => fake()->unique()->safeEmail(), 'password' => 'not-used']),
            ['Owner', 'Somebody else', 'Author'],
        );
        resolve(UserAccess::class)->assignGlobally($owner, RoleTemplate::Administrator->value);
        resolve(UserAccess::class)->assignGlobally($author, RoleTemplate::Author->value);

        return [$owner, $nobody, $author];
    }

    private function assertTheHostsPolicyDecides(): void
    {
        [$owner, $nobody] = $this->people();

        $this->assertTrue(Gate::forUser($owner)->allows('viewAny', HostAccount::class));
        $this->assertFalse(Gate::forUser($nobody)->allows('viewAny', HostAccount::class));
        Filament::getPanel('backoffice')?->resources([HostAccountResource::class]);
        $this->assertNull(HostAccountPolicies::notice());
        $this->assertSame(DoctorCheckOutcome::Passed, (new HostAccountPolicyCheck)->check()->outcome());
    }

    /** The doctor and the upgrade say the same sentence, and neither fails because of it. */
    private function assertSaid(string $sentence): void
    {
        // Nothing is said to a host that has no such screen.
        $this->assertNull(HostAccountPolicies::notice());
        Filament::getPanel('backoffice')?->resources([HostAccountResource::class]);

        // The report turns a failed check of a package into one that stops the install.
        $check = BuildDoctorReportAction::run()->checks->firstOrFail(static fn (DoctorCheckResultData $check): bool => $check->id === 'admin.host_accounts.policy');
        $this->assertSame(DoctorCheckOutcome::Warning, $check->outcome());
        $this->assertStringContainsString($sentence, $check->message);
        $this->assertStringContainsString(HostAccount::class, $check->message);

        Artisan::swap(Mockery::mock(Kernel::class, ['call' => 0, 'output' => '']));
        $context = new UpgradeContext([], [], []);
        resolve(RefreshAdminPanelUpgradeTask::class)->run($context);
        $this->assertContains($check->message, $context->takeNotes());
    }
}
