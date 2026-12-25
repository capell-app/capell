<?php

declare(strict_types=1);

use Capell\Admin\Enums\EditorEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Contracts\FrontendSettingsReaderInterface;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('settings');

beforeEach(function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
});

it('visit settings page', function (): void {
    get(SettingsPage::getUrl())
        ->assertSuccessful();
});

it('visit settings page when a frontend setting is missing', function (): void {
    DB::table('settings')
        ->where('group', 'frontend')
        ->where('name', 'minify_html')
        ->delete();

    Livewire::test(SettingsPage::class)
        ->assertSuccessful();
});

it('first-party settings schemas appear on the main settings page', function (): void {
    expect(CapellAdmin::settings()->html_editor)->toBe(EditorEnum::RichEditor)
        ->and(CapellCore::settings()->allowed_image_sources)->toBe('all')
        ->and(resolve(FrontendSettingsReaderInterface::class)->settings()->minify_html)->toBeTrue();

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertFormFieldExists('core.allowed_image_sources')
        ->assertFormFieldExists('admin.html_editor')
        ->assertFormFieldExists('frontend.minify_html');
});

it('saves frontend settings through the main settings page', function (): void {
    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSchemaComponentStateSet('frontend.minify_html', true)
        ->fillForm([
            'frontend' => ['minify_html' => false],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    assertDatabaseHas('settings', [
        'group' => 'frontend',
        'name' => 'minify_html',
    ]);
    expect(decodedSettingPayload('frontend', 'minify_html'))->toBeFalse();
});
