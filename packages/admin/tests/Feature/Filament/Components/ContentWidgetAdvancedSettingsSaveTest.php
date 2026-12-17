<?php

declare(strict_types=1);

use Capell\Admin\Actions\Widgets\MergeContentWidgetSettingsAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Admin\Tests\Fixtures\Widgets\StateIntegrityFilamentWidget;
use Capell\Core\Data\Presentation\PresentationPresetData;
use Capell\Core\Support\Presentation\PresentationPresetRegistry;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/**
 * Posts values to a widget's settings modal, including fields the modal does
 * not render for this user, and returns the widget's saved `__capell` state.
 *
 * @param  array<string, mixed>  $stored
 * @param  array<string, mixed>  $posted
 * @return array<string, mixed>
 */
function postWidgetSettings(array $stored, array $posted): array
{
    resolve(WidgetDiscovery::class)->register(StateIntegrityFilamentWidget::class);

    $component = new class extends Component implements HasActions, HasForms
    {
        use InteractsWithActions;
        use InteractsWithForms;

        /** @var array<string, mixed> */
        public array $data = [];

        public function form(Schema $schema): Schema
        {
            return $schema->statePath('data')->components([ContentBuilder::make('content')]);
        }

        public function render(): string
        {
            return '<div>{{ $this->form }}<x-filament-actions::modals /></div>';
        }
    };

    $livewire = Livewire::test($component::class)
        ->set('data.content', ['widget' => [
            'type' => 'capell-app.state-integrity',
            'data' => ['__capell' => $stored],
        ]]);

    $action = TestAction::make('settings')
        ->schemaComponent('content', schema: 'form')
        ->arguments(['item' => 'widget']);

    $livewire->mountAction($action);

    foreach ($posted as $path => $value) {
        $livewire->set('mountedActions.0.data.' . $path, $value);
    }

    $livewire->callMountedAction()->assertHasNoErrors();

    return $livewire->get('data.content.widget.data.__capell');
}

function actAsWidgetEditor(bool $advanced): void
{
    $permission = CapellPermission::ManageAdvancedPresentationSettings->name();
    Permission::findOrCreate($permission);

    Auth::login($advanced ? test()->createUserWithPermission($permission) : test()->createUser());
}

beforeEach(function (): void {
    resolve(PresentationPresetRegistry::class)->register(new PresentationPresetData(
        key: 'restricted',
        label: 'Restricted',
        icon: 'heroicon-o-lock-closed',
        description: 'Advanced preset.',
        advanced: true,
    ));
});

it('drops advanced presentation fields posted by a user without the permission', function (): void {
    actAsWidgetEditor(advanced: false);

    $saved = postWidgetSettings([], [
        'presentation.alignment' => 'left',
        'presentation.device_visibility' => 'custom_range',
        'presentation.min_viewport_width' => 100,
        'presentation.max_viewport_width' => 900,
        'presentation.connection_requirement' => 'fast_only',
        'presentation.custom_width' => '12rem',
        'resources.groups' => ['injected'],
    ]);

    expect($saved['presentation'])->toBe(['alignment' => 'left'])
        ->and($saved)->not->toHaveKey('resources');
});

it('does not trust advanced values handed to the merge action for a user without the permission', function (): void {
    actAsWidgetEditor(advanced: false);

    $merged = MergeContentWidgetSettingsAction::run([], [
        'presentation' => [
            'alignment' => 'left',
            'presentation_preset' => 'restricted',
            'device_visibility' => 'custom_range',
            'min_viewport_width' => 100,
            'max_viewport_width' => 900,
            'connection_requirement' => 'fast_only',
            'custom_width' => '12rem',
        ],
        'interactions' => [['label' => 'Open', 'presentation' => ['custom_width' => '12rem']]],
        'resources' => ['groups' => ['injected']],
    ]);

    expect($merged['__capell'])->toBe([
        'interactions' => [['label' => 'Open']],
        'presentation' => ['alignment' => 'left'],
    ]);
});

it('keeps stored advanced values when a user without the permission posts different ones', function (): void {
    actAsWidgetEditor(advanced: false);

    $saved = postWidgetSettings([
        'presentation' => ['alignment' => 'left', 'connection_requirement' => 'fast_only'],
        'resources' => ['groups' => ['stored']],
    ], [
        'presentation.alignment' => 'right',
        'presentation.connection_requirement' => 'hide_on_save_data',
        'resources.groups' => ['injected'],
    ]);

    expect($saved['presentation'])->toEqual(['alignment' => 'right', 'connection_requirement' => 'fast_only'])
        ->and($saved['resources'])->toBe(['groups' => ['stored']]);
});

it('does not let a user without the permission select an advanced preset', function (): void {
    actAsWidgetEditor(advanced: false);

    $saved = postWidgetSettings(
        ['presentation' => ['presentation_preset' => 'standard']],
        ['presentation.presentation_preset' => 'restricted', 'presentation.alignment' => 'right'],
    );

    expect($saved['presentation'])->toEqual(['presentation_preset' => 'standard', 'alignment' => 'right']);
});

it('lets a user without the permission save a widget that already uses an advanced preset', function (): void {
    actAsWidgetEditor(advanced: false);

    $saved = postWidgetSettings(
        ['presentation' => ['presentation_preset' => 'restricted']],
        ['presentation.alignment' => 'right'],
    );

    expect($saved['presentation'])->toEqual(['presentation_preset' => 'restricted', 'alignment' => 'right']);
});

it('enforces the permission on the presentation settings of interactions', function (): void {
    actAsWidgetEditor(advanced: false);

    $interaction = [
        'label' => 'Open',
        'target_type' => 'url',
        'url' => 'https://example.test',
    ];

    $saved = postWidgetSettings([
        'interactions' => [[...$interaction, 'presentation' => ['connection_requirement' => 'fast_only']]],
    ], [
        'interactions' => [
            [...$interaction, 'presentation' => ['connection_requirement' => 'hide_on_save_data']],
            [...$interaction, 'label' => 'New', 'presentation' => ['custom_width' => '12rem']],
        ],
    ]);

    expect($saved['interactions'])->toHaveCount(2)
        ->and($saved['interactions'][0]['presentation']['connection_requirement'])->toBe('fast_only')
        ->and($saved['interactions'][1]['presentation']['custom_width'] ?? null)->toBeNull();
});

it('saves advanced settings posted by a user with the permission', function (): void {
    actAsWidgetEditor(advanced: true);

    $saved = postWidgetSettings([], [
        'presentation.presentation_preset' => 'restricted',
        'presentation.connection_requirement' => 'fast_only',
    ]);

    expect($saved['presentation'])->toEqual([
        'presentation_preset' => 'restricted',
        'connection_requirement' => 'fast_only',
    ]);
});
