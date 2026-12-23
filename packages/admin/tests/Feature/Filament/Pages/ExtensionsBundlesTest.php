<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Notification;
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

    Livewire::test(ExtensionsPage::class)
        ->callAction('installBundle', arguments: ['bundle' => 'blog'])
        ->assertNotified(
            Notification::make()
                ->title('Added 1 extension from Blog.')
                ->body('Some extensions in this bundle are not in this application yet. Choose "Show commands" beside the bundle to see how to add them.')
                ->success()
                ->persistent(),
        );

    expect($installed->getArrayCopy())->toBe(['vendor/articles']);
});

it('shows the bundles but no install button to someone who cannot manage extensions', function (): void {
    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');

    Livewire::test(ExtensionsPage::class)
        ->assertSee('Start with a bundle')
        ->assertDontSee('Add bundle');
});
