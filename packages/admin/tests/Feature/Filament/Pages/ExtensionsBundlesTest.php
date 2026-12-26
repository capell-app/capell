<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\UpgradePage;
use Capell\Admin\Filament\Widgets\Extensions\InstalledExtensionsFilamentWidget;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('extension');

beforeEach(function (): void {
    Permission::create(['name' => 'View:ExtensionsPage', 'guard_name' => 'web']);
    Permission::create(['name' => ExtensionsPage::MANAGE_PERMISSION, 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo(['View:ExtensionsPage', ExtensionsPage::MANAGE_PERMISSION]);

    useInstallSiteTypes([
        'blog' => [
            'label' => 'Blog',
            'description' => 'A site for articles, with the admin and public pages.',
            'suite_description' => 'Articles with archives.',
            'packages' => ['capell-app/admin', 'capell-app/frontend'],
            'recommended' => ['vendor/articles' => 'Articles.', 'vendor/not-here' => 'Needs Composer.'],
        ],
    ]);
    CapellCore::registerPackage(name: 'vendor/articles');
});

it('offers bundles above the single extensions, each with what it gives the owner', function (): void {
    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertSeeInOrder(['Start with a bundle', 'Blog', 'Articles with archives.'])
        ->assertDontSee('with the admin and public pages')
        ->assertSee('Add bundle');
});

it('keeps the bundles closed at first, so the list of extensions starts near the top', function (): void {
    $html = Livewire::test(ExtensionsPage::class)->assertSee('Start with a bundle')->html();
    preg_match('/<section[^>]*data-capell-extension-bundles[^>]*>/s', $html, $block);
    preg_match('/isCollapsed:\s*(true|false)/', $block[0] ?? '', $collapsed);

    expect($collapsed[1] ?? 'no block')->toBe('true');
});

it('keeps the commands for packages this site does not have closed until someone asks for them', function (): void {
    $html = Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertSeeHtml('aria-controls="extension-bundle-blog-commands"')
        ->assertSee('Show commands')
        ->html();
    preg_match('/<div\s+id="extension-bundle-blog-commands"([^>]*)>.*?<\/pre>/s', $html, $commands);

    expect($commands[0] ?? '')->toContain('composer require vendor/not-here')
        ->and($commands[1] ?? '')->toContain('x-show="open"')->toContain('x-cloak')
        ->and(str_replace($commands[0] ?? '', '', $html))->not->toContain('composer require vendor/not-here');
});

it('installs the bundle packages this site already has when someone adds the bundle', function (): void {
    /** @var ArrayObject<int, string> $installed */
    $installed = new ArrayObject;
    app()->bind(InstallPackageAction::class, fn (): object => new readonly class($installed)
    {
        /** @param  ArrayObject<int, string>  $installed */
        public function __construct(private ArrayObject $installed) {}

        public function handle(PackageData $package): void
        {
            $this->installed->append($package->name);
        }
    });

    // The permission sync runs in its own process and answers who gained something.
    $this->freezeSecond();
    $processes = FakeProcessFactory::bind()->push(output: 'Capell admin permissions synced.' . PHP_EOL . '{"access":{"vendor/articles":["author","editor"]}}');

    Livewire::test(ExtensionsPage::class)
        ->callAction('installBundle', arguments: ['bundle' => 'blog'])
        ->assertNotified(
            Notification::make()
                ->title('Added 1 extension from Blog.')
                ->body('Authors and Editors can now use Articles. Some extensions in this bundle are not in this application yet. Choose "Show commands" beside the bundle to see how to add them.')
                ->success()
                ->persistent(),
        );

    expect($installed->getArrayCopy())->toBe(['vendor/articles'])
        ->and($processes->commands()[0] ?? [])->toContain('--added=vendor/articles:' . now()->getTimestamp());
});

it('tells the owner who can use an extension added on its own', function (): void {
    CapellCore::registerPackage(name: 'vendor/articles', path: __DIR__, version: '1.0.0');
    CapellAdmin::registerExtensionPage('vendor/articles', UpgradePage::class);
    InstallPackageAction::mock()->shouldReceive('handle')->once();
    $this->freezeSecond();
    $processes = FakeProcessFactory::bind()->push(output: '{"access":{"vendor/articles":["editor","administrator"]}}');

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->callTableAction('installExtension', record: 'vendor/articles')
        ->assertNotified(
            Notification::make('extension-installed')
                ->title('Articles installed')
                ->body('The extension is installed in Capell and ready to configure. Editors and Administrators can now use Articles.')
                ->success(),
        );

    expect($processes->commands()[0] ?? [])->toContain('--added=vendor/articles:' . now()->getTimestamp());
});

it('shows the bundles but no install button to someone who cannot manage extensions', function (): void {
    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');

    Livewire::test(ExtensionsPage::class)
        ->assertSee('Start with a bundle')
        ->assertDontSee('Add bundle');
});

it('warns instead of reporting success when the setup of an added extension did not finish', function (): void {
    CapellCore::registerPackage(name: 'vendor/articles', path: __DIR__, version: '1.0.0');
    CapellAdmin::registerExtensionPage('vendor/articles', UpgradePage::class);
    FakeProcessFactory::bind()->push(output: '{"access":{}}')->push(output: '{"access":{}}');
    CapellCore::getPackage('vendor/articles')->setupCommand = 'test:articles-setup';
    Artisan::command('test:articles-setup', fn (): int => 1);
    InstallPackageAction::mock()->shouldReceive('handle')->twice();
    $sentence = __('capell-core::extensions.setup.failed', ['extensions' => 'vendor/articles', 'command' => 'php artisan capell:extension-install vendor/articles']);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->callTableAction('installExtension', record: 'vendor/articles')
        ->assertNotified(
            Notification::make('extension-setup-unfinished')
                ->title(__('capell-admin::message.extension_install_failed', ['extension' => 'Articles']))
                ->body($sentence)
                ->warning()
                ->persistent(),
        );

    Livewire::test(ExtensionsPage::class)
        ->callAction('installBundle', arguments: ['bundle' => 'blog'])
        ->assertNotified(
            Notification::make('extension-bundle-installed')
                ->title('Added 1 extension from Blog.')
                ->body($sentence . ' ' . __('capell-admin::extension_bundles.not_downloaded'))
                ->warning()
                ->persistent(),
        );
});
