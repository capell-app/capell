<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Install;

use Acme\HostPanel\HostPanelProvider;
use Acme\HostPanel\Models\HostMember;
use Acme\HostPanel\Models\Shop\Product;
use Acme\HostPanel\Models\Shop\Voucher;
use Acme\HostPanel\Policies\OwnersVoucherPolicy;
use Acme\HostPanel\Policies\Shop\ProductPolicy;
use Capell\Admin\Filament\Actions\Users\ImpersonateAction;
use Capell\Admin\Filament\Components\Forms\FileUpload as AdminFileUpload;
use Capell\Admin\Policies\PagePolicy;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Core\Data\VendorAssetData;
use Capell\Core\Enums\VendorAssetEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\Install\ApplicationInstallation;
use Capell\Core\Support\Media\GuardedFileAdder;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Tests\Fixtures\Models\User;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use MichalOravec\PaginateRoute\PaginateRouteServiceProvider;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\ImpersonateManager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * An application with its own panel, people, roles and policies: with Capell only required by Composer, and
 * with Capell installed standalone.
 */
final class ApplicationBeforeInstallTest extends AdminTestCase
{
    /** @var array<string, class-string<Model>> */
    private array $earlierMorphMap = [];

    private static bool $policiesWritten = false;

    private bool $earlierMorphRule = false;

    protected function setUp(): void
    {
        // Both are kept for the whole test process, so an earlier test must not decide what is seen here.
        $this->earlierMorphMap = Relation::morphMap();
        $this->earlierMorphRule = Relation::requiresMorphMap();
        Relation::morphMap([], merge: false);
        Relation::requireMorphMap(false);

        // Providers read the record as they register, so it is there before the application starts.
        $path = self::applicationBasePath() . '/storage/framework/cache/capell-installation.json';
        $files = new Filesystem;
        $files->delete($path);

        $recorded = match ($this->dataName()) {
            'with a record of the installation' => true,
            'installed before Capell kept a record' => null,
            default => false,
        };

        if ($recorded !== null) {
            $files->ensureDirectoryExists(dirname($path));
            $files->put($path, json_encode(['installed' => $recorded, 'checked_at' => Date::now()->getTimestamp()], JSON_THROW_ON_ERROR));
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        File::delete($this->app->make(ApplicationInstallation::class)->path());
        parent::tearDown();
        Relation::morphMap($this->earlierMorphMap, merge: false);
        Relation::requireMorphMap($this->earlierMorphRule);
    }

    /** @return iterable<string, array{}> */
    public static function installedApplications(): iterable
    {
        yield 'installed before Capell kept a record' => [];
        yield 'with a record of the installation' => [];
    }

    public function test_capell_leaves_an_application_as_it_is_until_it_is_installed(): void
    {
        $this->assertFalse(Relation::requiresMorphMap());
        // The test base names its own user model; Capell adds nothing.
        $this->assertSame(['user', User::class], array_keys(Relation::morphMap()));
        $this->assertSame(HostMember::class, (new HostMember)->getMorphClass());
        $this->assertSame(Product::class, (new Product)->getMorphClass());

        // A role the application stored under the name of its model is still found.
        $member = HostMember::query()->create(['name' => 'Owner', 'email' => 'owner@acme.test', 'password' => 'not-used']);
        $role = DB::table('roles')->insertGetId(['name' => 'shop_manager', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => HostMember::class, 'model_id' => $member->getKey()]);
        $this->assertTrue($member->hasRole('shop_manager'));

        $this->assertInstanceOf(ProductPolicy::class, Gate::getPolicyFor(Product::class));
        $this->assertNull(Gate::getPolicyFor(HostMember::class));

        $this->assertFalse(Route::has('capell-frontend.page'));
        $this->assertFalse(Route::has('capell.admin.preview-page'));
    }

    public function test_an_application_keeps_its_own_media_model_until_capell_is_installed(): void
    {
        $this->assertSame(SpatieMedia::class, config('media-library.media_model'));
        $this->assertNotInstanceOf(GuardedFileAdder::class, $this->app->make(FileAdder::class));
    }

    public function test_an_application_keeps_its_own_panel_user_role_until_capell_is_installed(): void
    {
        $this->assertTrue(config('filament-shield.panel_user.enabled'));
    }

    public function test_an_application_keeps_its_own_upload_fields_until_capell_is_installed(): void
    {
        $this->assertSame(FileUpload::class, FileUpload::make('photo')::class);
        $this->assertSame(SpatieMediaLibraryFileUpload::class, SpatieMediaLibraryFileUpload::make('photo')::class);
        $this->assertFalse(FileUpload::make('photo')->shouldPreventFilePathTampering());
    }

    public function test_an_application_decides_itself_who_acts_as_somebody_else_until_capell_is_installed(): void
    {
        $member = HostMember::query()->create(['name' => 'Owner', 'email' => 'owner@acme.test', 'password' => 'not-used']);
        $other = HostMember::query()->create(['name' => 'Member', 'email' => 'member@acme.test', 'password' => 'not-used']);
        $this->actingAs($member);

        $this->assertNotInstanceOf(ImpersonateAction::class, Impersonate::make());
        $this->assertTrue($this->app->make(ImpersonateManager::class)->enter($member, $other, 'web'));
    }

    public function test_an_installation_that_begins_registers_what_was_held_back(): void
    {
        $this->app->make(ApplicationInstallation::class)->begin();

        $this->assertTrue(Relation::requiresMorphMap());
        $this->assertSame('page', (new Page)->getMorphClass());
        $this->assertNotNull(Gate::getPolicyFor(Page::class));
        $this->assertTrue(Route::has('capell-frontend.page'));
        $this->assertTrue(Route::has('capell.admin.preview-page'));
        $this->assertSame(Media::class, config('media-library.media_model'));
        $this->assertInstanceOf(GuardedFileAdder::class, $this->app->make(FileAdder::class));
        $this->assertFalse(config('filament-shield.panel_user.enabled'));
        $this->assertTrue(Event::hasListeners('eloquent.creating: ' . Media::class));
        $this->assertInstanceOf(AdminFileUpload::class, FileUpload::make('photo'));
        $this->assertInstanceOf(ImpersonateAction::class, Impersonate::make());
        // The next process finds the installation too.
        $this->assertTrue(new ApplicationInstallation($this->app)->isInstalled());
    }

    public function test_a_command_of_capell_has_what_it_needs_before_an_installation(): void
    {
        $stylesheets = static fn (): bool => CapellCore::getVendorAssetsForType(VendorAssetEnum::TailwindImport)
            ->contains(static fn (VendorAssetData $asset): bool => $asset->value === 'resources/css/capell-frontend.css');
        $this->assertFalse($stylesheets());

        Event::dispatch(new CommandStarting('migrate', new ArrayInput([]), new NullOutput));
        Event::dispatch(new CommandStarting('capell:install', new ArrayInput([]), new NullOutput));
        $this->assertFalse($stylesheets());

        Event::dispatch(new CommandStarting('capell:frontend-tailwind-assets', new ArrayInput([]), new NullOutput));
        $this->assertTrue($stylesheets());
        $this->assertSame('page', (new Page)->getMorphClass());
        // The application still counts as not installed in every other process.
        $this->assertFalse(new ApplicationInstallation($this->app)->isInstalled());
    }

    #[DataProvider('installedApplications')]
    public function test_an_installed_standalone_site_keeps_its_type_names_and_routes(): void
    {
        $this->assertTrue(Relation::requiresMorphMap());
        $this->assertSame('User', (new HostMember)->getMorphClass());
        $this->assertSame(HostMember::class, Relation::getMorphedModel('User'));
        $this->assertSame(HostMember::class, Relation::getMorphedModel(HostMember::class));
        $this->assertSame('page', (new Page)->getMorphClass());
        $this->assertTrue(Route::has('capell-frontend.page'));
        $this->assertTrue(Route::has('capell.admin.preview-page'));
    }

    #[DataProvider('installedApplications')]
    public function test_a_standalone_site_finds_policies_where_laravel_does(): void
    {
        $this->assertInstanceOf(ProductPolicy::class, Gate::getPolicyFor(Product::class));
    }

    #[DataProvider('installedApplications')]
    public function test_a_policy_the_owner_wrote_for_a_model_of_a_package_goes_before_the_package(): void
    {
        $this->writePoliciesOfAnOwnerAndAPackage();

        $this->assertInstanceOf(OwnersVoucherPolicy::class, Gate::getPolicyFor(Voucher::class));
        $this->assertInstanceOf(ProductPolicy::class, Gate::getPolicyFor('Acme\HostPanel\Models\Shop\Ticket'));
    }

    #[DataProvider('installedApplications')]
    public function test_inside_a_panel_of_the_application_the_policy_that_names_the_model_of_a_package_goes_first(): void
    {
        config(['capell.install.mode' => 'embedded']);
        $this->writePoliciesOfAnOwnerAndAPackage();

        $this->assertInstanceOf(OwnersVoucherPolicy::class, Gate::getPolicyFor(Voucher::class));
        // This one may be for a model of the application's own with the same name.
        $this->assertInstanceOf(PagePolicy::class, Gate::getPolicyFor('Acme\HostPanel\Models\Shop\Ticket'));
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...array_values(array_map(
                static fn (string $provider): string => $provider === AdminPanelProvider::class ? HostPanelProvider::class : $provider,
                parent::getPackageProviders($app),
            )),
            PaginateRouteServiceProvider::class,
            FrontendServiceProvider::class,
        ];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        HostPanelProvider::$embedded = false;
        parent::getEnvironmentSetUp($app);
        $app->make(Repository::class)->set('auth.providers.users.model', HostMember::class);
    }

    /**
     * The test base chooses these for Capell; an application starts with those of the libraries.
     *
     * @param  array<int, string>|null  $packages
     */
    #[Override]
    protected function registerPackageConfigs(Application $app, ?array $packages = null): void
    {
        // What the providers decided as they registered, which the test base replaces.
        $mediaModel = $app->make(Repository::class)->get('media-library.media_model');
        parent::registerPackageConfigs($app, $packages);
        $app->make(Repository::class)->set([
            'media-library.media_model' => $mediaModel,
            'filament-shield.panel_user.enabled' => true,
        ]);
    }

    /** Two models of a package with a policy each, and in App\Policies one of the same name for both. */
    private function writePoliciesOfAnOwnerAndAPackage(): void
    {
        // Kept for the whole test process, so only the first test writes them.
        if (self::$policiesWritten) {
            return;
        }

        $policies = [
            'App\Policies\VoucherPolicy' => OwnersVoucherPolicy::class,
            'Acme\HostPanel\Policies\Shop\VoucherPolicy' => PagePolicy::class,
            'App\Policies\TicketPolicy' => ProductPolicy::class,
            'Acme\HostPanel\Policies\Shop\TicketPolicy' => PagePolicy::class,
        ];

        foreach ($policies as $name => $policy) {
            class_alias($policy, $name);
        }

        self::$policiesWritten = true;
    }
}
