<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Admin\Filament\Components\Forms\Presentation\PresentationSettingsSchema;
use Capell\Admin\Filament\Components\Forms\Presentation\ResourceSettingsSchema;
use Capell\Core\Enums\PresentationDeliveryMode;
use Capell\Core\Enums\PresentationLoadingStrategy;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Permission;

it('hides advanced presentation controls from normal editors', function (): void {
    Auth::login(test()->createUser());

    $schema = PresentationSettingsSchema::make();
    $visibleFields = visibleSectionFieldNames($schema);

    expect($visibleFields)->toContain('delivery_mode', 'loading_strategy', 'lazy_policy')
        ->and(PresentationSettingsSchema::advancedFieldNames())->toContain('device_visibility', 'connection_requirement')
        ->and(array_intersect($visibleFields, PresentationSettingsSchema::advancedFieldNames()))->toBe([]);
});

it('shows advanced presentation controls to permitted editors', function (): void {
    Permission::findOrCreate(CapellPermission::ManageAdvancedPresentationSettings->name());
    Auth::login(test()->createUserWithPermission(CapellPermission::ManageAdvancedPresentationSettings->name()));

    expect(visibleSectionFieldNames(PresentationSettingsSchema::make()))
        ->toContain('delivery_mode', 'device_visibility', 'connection_requirement');
});

it('maps lazy policy choices onto existing presentation fields', function (): void {
    expect(PresentationSettingsSchema::presentationSettingsForLazyPolicy('server-rendered'))->toBe([
        'delivery_mode' => PresentationDeliveryMode::ServerRendered->value,
        'loading_strategy' => PresentationLoadingStrategy::Eager->value,
    ])
        ->and(PresentationSettingsSchema::presentationSettingsForLazyPolicy('visible'))->toBe([
            'delivery_mode' => PresentationDeliveryMode::LazyFragment->value,
            'loading_strategy' => PresentationLoadingStrategy::Visible->value,
        ])
        ->and(PresentationSettingsSchema::presentationSettingsForLazyPolicy('interaction'))->toBe([
            'delivery_mode' => PresentationDeliveryMode::LazyFragment->value,
            'loading_strategy' => PresentationLoadingStrategy::Interaction->value,
        ])
        ->and(PresentationSettingsSchema::presentationSettingsForLazyPolicy('idle'))->toBe([
            'delivery_mode' => PresentationDeliveryMode::LazyFragment->value,
            'loading_strategy' => PresentationLoadingStrategy::Idle->value,
        ])
        ->and(PresentationSettingsSchema::lazyPolicyFor(PresentationDeliveryMode::LazyFragment->value, PresentationLoadingStrategy::Interaction->value))->toBe('interaction')
        ->and(PresentationSettingsSchema::lazyPolicyFor(PresentationDeliveryMode::ServerRendered->value, PresentationLoadingStrategy::Visible->value))->toBe('server-rendered');
});

it('shows resource controls with package resource group options for advanced editors', function (): void {
    Permission::findOrCreate(CapellPermission::ManageAdvancedPresentationSettings->name());
    Auth::login(test()->createUserWithPermission(CapellPermission::ManageAdvancedPresentationSettings->name()));

    app()->instance('capell.frontend.resource-group-options', fn (): array => [
        'package.gallery' => 'Gallery resources',
    ]);

    expect(visibleSectionFieldNames(ResourceSettingsSchema::make()))->toContain('groups', 'loading_overrides')
        ->and(ResourceSettingsSchema::resourceGroupOptions())->toHaveKey('package.gallery', 'Gallery resources');
});

it('keeps selected resource metadata under the capell resources state', function (): void {
    Permission::findOrCreate(CapellPermission::ManageAdvancedPresentationSettings->name());
    Auth::login(test()->createUserWithPermission(CapellPermission::ManageAdvancedPresentationSettings->name()));

    $builder = ContentBuilder::make('content');
    $state = [
        [
            'type' => 'gallery',
            'data' => [
                '__capell' => [
                    'presentation' => [
                        'delivery_mode' => PresentationDeliveryMode::LazyFragment->value,
                        'loading_strategy' => PresentationLoadingStrategy::Visible->value,
                    ],
                    'resources' => [
                        'groups' => ['package.gallery'],
                        'loading_overrides' => [
                            [
                                'group' => 'package.gallery',
                                'loading_strategy' => PresentationLoadingStrategy::Idle->value,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    expect($builder->mutateDehydratedState($state)[0]['data']['__capell']['resources'])->toBe([
        'groups' => ['package.gallery'],
        'loading_overrides' => [
            [
                'group' => 'package.gallery',
                'loading_strategy' => PresentationLoadingStrategy::Idle->value,
            ],
        ],
    ]);
});

/**
 * @param  array<int, mixed>  $sections
 * @return list<string> the fields in the sections the signed-in person is shown
 */
function visibleSectionFieldNames(array $sections): array
{
    /** @var list<string> $fieldNames */
    $fieldNames = collect($sections)
        ->filter(fn (mixed $section): bool => $section instanceof Section && $section->isVisible())
        ->flatMap(function (Section $section): array {
            $components = $section->getDefaultChildComponents();

            return is_array($components) ? $components : [];
        })
        ->filter(fn (mixed $component): bool => $component instanceof Field)
        ->map(fn (Field $component): string => $component->getName())
        ->values()
        ->all();

    return $fieldNames;
}
