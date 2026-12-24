<?php

declare(strict_types=1);

use Capell\Admin\Actions\Widgets\EnforceAdvancedContentWidgetSettingsAction;
use Capell\Admin\Actions\Widgets\MergeContentWidgetSettingsAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Admin\Tests\Fixtures\Widgets\StateIntegrityFilamentWidget;
use Capell\Core\Data\Presentation\PresentationPresetData;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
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
 * @param  list<string>  $errors  Fields expected to fail validation.
 * @return array<string, mixed>
 */
function postWidgetSettings(array $stored, array $posted, array $errors = []): array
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

    $livewire->callMountedAction();

    $errors === []
        ? $livewire->assertHasNoErrors()
        : $livewire->assertHasErrors(array_map(static fn (string $field): string => 'mountedActions.0.data.' . $field, $errors));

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

it('rejects an advanced preset posted through the form by a user without the permission', function (): void {
    actAsWidgetEditor(advanced: false);

    $saved = postWidgetSettings(
        ['presentation' => ['presentation_preset' => 'standard']],
        ['presentation.presentation_preset' => 'restricted'],
        errors: ['presentation.presentation_preset'],
    );

    expect($saved['presentation'])->toBe(['presentation_preset' => 'standard']);
});

it('rejects an advanced preset posted for an interaction by a user without the permission', function (): void {
    actAsWidgetEditor(advanced: false);

    $interaction = ['label' => 'Open', 'target_type' => 'url', 'url' => 'https://example.test'];

    postWidgetSettings([], [
        'interactions' => [[...$interaction, 'presentation' => ['presentation_preset' => 'restricted']]],
    ], errors: ['interactions.0.presentation.presentation_preset']);
});

it('lets a user without the permission save a widget that already uses an advanced preset', function (): void {
    actAsWidgetEditor(advanced: false);

    $saved = postWidgetSettings(
        ['presentation' => ['presentation_preset' => 'restricted']],
        ['presentation.alignment' => 'right'],
    );

    expect($saved['presentation'])->toEqual(['presentation_preset' => 'restricted', 'alignment' => 'right']);
});

it('lets a user without the permission save an interaction that already uses an advanced preset', function (): void {
    actAsWidgetEditor(advanced: false);

    $interaction = ['label' => 'Open', 'target_type' => 'url', 'url' => 'https://example.test'];

    $saved = postWidgetSettings(
        ['interactions' => [[...$interaction, 'presentation' => ['presentation_preset' => 'restricted']]]],
        ['interactions' => [$interaction]],
    );

    expect($saved['interactions'][0]['presentation'])->toBe(['presentation_preset' => 'restricted']);
});

/**
 * Saves a Blocks page after writing straight into the editor's Livewire state,
 * as a crafted request can without opening the settings modal.
 *
 * @param  array<string, mixed>  $stored
 * @param  array<string, mixed>  $posted  Values keyed by path below the first widget's data.
 * @return array<string, mixed> The first widget's saved `__capell` state.
 */
function savePageWithPostedWidgetState(bool $advanced, array $stored, array $posted): array
{
    resolve(WidgetDiscovery::class)->register(StateIntegrityFilamentWidget::class);

    $language = Language::factory()->createOne();
    $page = Page::factory()
        ->recycle($language)
        ->withTranslations($language, contentStructure: ContentStructure::Blocks)
        ->createOne(['content_structure_override' => ContentStructure::Blocks->value]);
    $translation = $page->translations()->sole();
    $translation->forceFill(['content' => [[
        'type' => 'capell-app.state-integrity',
        'data' => ['__capell' => $stored],
    ]]])->save();

    $permissions = ['View:Page', 'Update:Page', 'Publish:Page'];

    if ($advanced) {
        $permissions[] = CapellPermission::ManageAdvancedPresentationSettings->name();
    }

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $editor = test()->createUserWithPermission($permissions);
    $editor->assignedSiteIds = collect([$page->site_id]);

    test()->actingAs($editor);

    $livewire = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful();

    $path = sprintf('data.translations.record-%d.content', $translation->getKey());
    $item = array_key_first($livewire->get($path));

    foreach ($posted as $key => $value) {
        $livewire->set(sprintf('%s.%s.data.%s', $path, $item, $key), $value);
    }

    $livewire->call('save')->assertHasNoFormErrors();

    $content = $translation->refresh()->content;

    return $content[0]['data']['__capell'];
}

it('drops advanced fields posted directly into a page save by a user without the permission', function (): void {
    $id = '6f1c7a52-2f0e-4c55-9a43-0a7f3a5f6b01';

    $saved = savePageWithPostedWidgetState(false, ['instance_id' => $id], [
        '__capell.presentation' => [
            'alignment' => 'left',
            'presentation_preset' => 'restricted',
            'device_visibility' => 'custom_range',
            'min_viewport_width' => 100,
            'max_viewport_width' => 900,
            'connection_requirement' => 'fast_only',
            'custom_width' => '12rem',
        ],
        '__capell.interactions' => [['label' => 'Open', 'presentation' => ['custom_width' => '12rem']]],
        '__capell.resources' => ['groups' => ['injected']],
    ]);

    expect($saved)->toEqual([
        'instance_id' => $id,
        'presentation' => ['alignment' => 'left'],
        'interactions' => [['label' => 'Open']],
    ]);
});

it('keeps stored advanced values when a page save by a user without the permission changes or removes them', function (array $stored, array $posted): void {
    $saved = savePageWithPostedWidgetState(false, $stored, $posted);

    expect($saved['presentation'])->toEqual(['connection_requirement' => 'fast_only', 'presentation_preset' => 'restricted'])
        ->and($saved['resources'])->toBe(['groups' => ['stored']]);
})->with(function (): array {
    $advanced = [
        'presentation' => ['connection_requirement' => 'fast_only', 'presentation_preset' => 'restricted'],
        'resources' => ['groups' => ['stored']],
    ];
    $identified = ['instance_id' => '6f1c7a52-2f0e-4c55-9a43-0a7f3a5f6b01', ...$advanced];
    $changes = [
        '__capell.presentation' => ['connection_requirement' => 'hide_on_save_data'],
        '__capell.resources' => ['groups' => ['injected']],
    ];

    return [
        'changed' => [$identified, $changes],
        'removed' => [$identified, ['__capell.presentation' => null, '__capell.resources' => null]],
        'stored before widgets had identifiers' => [$advanced, $changes],
    ];
});

it('drops resource settings posted at the alternative paths the frontend reads', function (): void {
    resolve(WidgetDiscovery::class)->register(StateIntegrityFilamentWidget::class);
    actAsWidgetEditor(advanced: false);

    $content = EnforceAdvancedContentWidgetSettingsAction::run([], [[
        'type' => 'capell-app.state-integrity',
        'data' => [],
        '__capell' => ['resources' => ['groups' => ['injected']]],
        'meta' => ['resources' => ['groups' => ['injected']]],
        'resources' => ['groups' => ['injected']],
    ]]);

    expect($content)->toBe([['type' => 'capell-app.state-integrity', 'data' => []]]);
});

it('saves advanced fields posted directly into a page save by a user with the permission', function (): void {
    $saved = savePageWithPostedWidgetState(true, [], [
        '__capell.presentation' => ['connection_requirement' => 'fast_only'],
    ]);

    expect($saved['presentation'])->toBe(['connection_requirement' => 'fast_only']);
});
