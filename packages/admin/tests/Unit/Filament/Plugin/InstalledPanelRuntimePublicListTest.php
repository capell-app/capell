<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Unit\Filament\Plugin;

use Capell\Admin\Actions\Pages\IssuePagePreviewTokenAction;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Support\PanelOwnership;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\PackageSecurityDenyMiddleware;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\PackageSecurityDenyRuntimeProvider;
use Capell\Core\Models\Page;
use Closure;
use Filament\Auth\Pages\Login;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Auth\Pages\Register;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/** Each panel route that serves guests is justified, and nothing else skips the panel's authentication. */
final class InstalledPanelRuntimePublicListTest extends AdminTestCase
{
    private const string BODY = 'public panel route served';

    /** Sign-in, registration and password reset serve visitors who cannot have signed in yet. */
    #[TestWith([Login::class])]
    #[TestWith([Register::class])]
    #[TestWith([RequestPasswordReset::class])]
    #[TestWith([ResetPassword::class])]
    public function test_filament_sign_in_pages_registered_by_the_panel_serve_guests(string $page): void
    {
        $this->panelRoutes(static fn () => Route::get('/admin/runtime-public-entry', $page)->name('runtime-public-entry'));

        $ownership = PanelOwnership::of(Route::getRoutes()->getByName('filament.admin.runtime-public-entry') ?? throw new RuntimeException('Missing route.'));
        $this->assertTrue($ownership?->ownedBy('admin'));
        $this->assertTrue($ownership->guests);
    }

    /** The panel's own sign-in and password reset pages serve guests without package authentication. */
    public function test_the_panels_sign_in_pages_serve_guests_without_package_authentication(): void
    {
        $this->get(route('filament.admin.auth.login'))->assertOk()->assertDontSee(PackageSecurityDenyMiddleware::BODY);
        $this->get(route('filament.admin.auth.password-reset.request'))->assertOk()->assertDontSee(PackageSecurityDenyMiddleware::BODY);
    }

    /** A route's name does not make it a sign-in page: only Filament's sign-in pages serve guests. */
    public function test_a_route_named_like_a_sign_in_page_keeps_the_panels_authentication(): void
    {
        $this->panelRoutes(static fn () => Route::get('/admin/runtime-named-entry', static fn (): string => self::BODY)->middleware(Authenticate::class)->name('runtime.auth.login'));

        $this->get('/admin/runtime-named-entry')->assertRedirect('/admin/login');
    }

    /** Email verification serves signed-in users, so it keeps the panel's authentication and package security. */
    #[TestWith(['auth.email-verification.prompt'])]
    #[TestWith(['auth.email-verification.verify'])]
    public function test_email_verification_routes_keep_package_authentication(string $suffix): void
    {
        $this->panelRoutes(static fn () => Route::get('/admin/runtime-verification', static fn (): string => self::BODY)->middleware(Authenticate::class)->name($suffix));
        $this->actingAsAdmin();

        $this->get('/admin/runtime-verification')
            ->assertForbidden()
            ->assertSee(PackageSecurityDenyMiddleware::BODY)
            ->assertDontSee(self::BODY);
    }

    /** A preview link is not public: its signature proves the link was issued, and the viewer still signs in to the panel. */
    public function test_previews_run_under_the_panels_sign_in_package_security_and_their_signature(): void
    {
        foreach (['capell.admin.preview-page', 'capell.admin.theme-preview'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertInstanceOf(\Illuminate\Routing\Route::class, $route);
            $middleware = resolve(Router::class)->gatherRouteMiddleware($route);
            $this->assertContains(Authenticate::class, $middleware);
            $this->assertContains(ValidateSignature::class, $middleware);
        }

        $page = Page::factory()->createOne();
        $signed = IssuePagePreviewTokenAction::run($page);
        $unsigned = route('capell.admin.preview-page', ['page' => $page]);
        $signIn = route('filament.admin.auth.login');

        // Signed out, even a validly signed link is sent to the panel sign-in rather than served.
        $this->get($unsigned)->assertRedirect($signIn);
        $this->get($signed)->assertRedirect($signIn);
        $this->get($signed . 'x')->assertRedirect($signIn);

        // Signed in, the panel's package security applies to previews like every other panel route.
        $this->actingAsAdmin();

        foreach ([$signed, $unsigned, $signed . 'x'] as $url) {
            $this->get($url)->assertForbidden()->assertSee(PackageSecurityDenyMiddleware::BODY);
        }
    }

    public function test_public_framework_actions_in_guest_groups_stay_public_after_resynchronisation(): void
    {
        $this->panelRoutes(static fn () => Route::get('/admin/runtime-public-script', [FrontendAssets::class, 'returnJavaScriptAsFile']));
        $runtime = resolve(InstalledPanelRuntime::class);
        $panel = FilamentPanels::get('admin');
        $runtime->extend($panel);
        resolve(Router::class)->aliasMiddleware('runtime-unused-auth', Authenticate::class);
        $runtime->extend($panel);

        $this->get('/admin/runtime-public-script')->assertOk();
        $this->get('/admin/runtime-public-script')->assertOk();
    }

    public function test_public_framework_actions_in_authenticated_groups_keep_package_authentication(): void
    {
        $this->panelRoutes(static function (): void {
            Route::middleware(Authenticate::class)->group(static function (): void {
                Route::get('/admin/runtime-authenticated-script', [FrontendAssets::class, 'returnJavaScriptAsFile']);
            });
        });
        $this->actingAsAdmin();

        $this->get('/admin/runtime-authenticated-script')->assertForbidden()->assertSee(PackageSecurityDenyMiddleware::BODY);
    }

    public function test_public_framework_actions_cannot_exclude_authentication_from_an_authenticated_group(): void
    {
        $this->panelRoutes(static function (): void {
            Route::middleware(Authenticate::class)->group(static function (): void {
                Route::get('/admin/runtime-excluded-script', [FrontendAssets::class, 'returnJavaScriptAsFile'])->withoutMiddleware(Authenticate::class);
            });
        });

        $this->get('/admin/runtime-excluded-script')->assertStatus(503);
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...parent::getPackageProviders($app), PackageSecurityDenyRuntimeProvider::class];
    }

    /** Register routes in the admin panel's route group, as Filament registers the panel's own routes. */
    private function panelRoutes(Closure $routes): void
    {
        Route::middleware(FilamentPanels::get('admin')->getMiddleware())->name('filament.admin.')->group($routes);
        Route::getRoutes()->refreshNameLookups();
    }
}
