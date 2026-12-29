<?php

declare(strict_types=1);

use Capell\Admin\Actions\Agent\UpdateAgentSettingsAction;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Finder\Finder;

uses(CreatesAdminUser::class)->group('admin', 'settings');

beforeEach(function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
});

/** Code and views that can read a setting, without the classes that define, show or save one. */
function codeThatReadsSettings(): string
{
    $packages = dirname(__DIR__, 4) . '/packages';
    $code = '';

    foreach (new Finder()->files()->name('*.php')->in([$packages . '/*/src', $packages . '/*/resources/views'])->notPath('Filament/Settings')->notName('Update*SettingsAction.php') as $file) {
        $code .= $file->getContents();
    }

    return $code;
}

it('shows no setting that nothing reads', function (): void {
    $registry = resolve(SettingsSchemaRegistry::class);
    $code = codeThatReadsSettings();
    $shown = [];
    $unread = [];

    foreach (Livewire::test(SettingsPage::class)->instance()->form->getFlatFields(withHidden: true) as $field) {
        /** @var Field $field */
        $path = str($field->getStatePath())->after('data.')->explode('.');
        [$group, $setting] = [(string) $path->get(0), (string) $path->get(1)];
        $settings = $registry->getSettingsClass($group);
        if ($settings === null) {
            continue;
        }

        if (! property_exists($settings, $setting)) {
            continue;
        }

        $shown[] = $group . '.' . $setting;

        if (preg_match('/->' . preg_quote($setting, '/') . '\b(?!\s*=[^=>])/', $code) !== 1) {
            $unread[] = $group . '.' . $setting;
        }
    }

    // Show a setting only when changing it changes something: read it somewhere, or take it off the screen.
    expect(array_values(array_unique($unread)))->toBe([])
        ->and($shown)->toContain('core.allowed_image_sources', 'admin.show_helper_tooltips', 'admin.my_work_queue_limit', 'frontend.minify_html', 'theme_studio.brandProfile');
});

it('takes away the settings that changed nothing and leaves what was stored for them', function (string $group, string $setting, mixed $stored): void {
    $class = resolve(SettingsSchemaRegistry::class)->getSettingsClass($group);
    DB::table('settings')->updateOrInsert(['group' => $group, 'name' => $setting], ['locked' => false, 'payload' => json_encode($stored, JSON_THROW_ON_ERROR)]);
    app()->forgetInstance((string) $class);

    Livewire::test(SettingsPage::class)
        ->assertFormFieldDoesNotExist($group . '.' . $setting)
        ->fillForm(['frontend' => ['minify_html' => false], 'core' => ['allow_relative_image_urls' => false], 'admin' => ['my_work_queue_limit' => 20]])
        ->call('save')
        ->assertHasNoFormErrors();

    // Neither may an agent send it: the same value would be put back otherwise.
    expect(fn (): array => resolve(UpdateAgentSettingsAction::class)->handle($group, [$setting => $stored]))
        ->toThrow(ValidationException::class);

    expect(property_exists((string) $class, $setting))->toBeFalse()
        ->and(decodedSettingPayload($group, $setting))->toBe($stored);
})->with([
    'page cache switch' => ['frontend', 'cache_enabled', false],
    'page cache time' => ['frontend', 'cache_ttl', 7200],
    'sitemap switch' => ['frontend', 'generate_sitemap', false],
    'host language code' => ['core', 'default_locale', 'fr'],
    'spend window' => ['admin', 'ai_orchestrator_spend_window_days', 14],
]);
