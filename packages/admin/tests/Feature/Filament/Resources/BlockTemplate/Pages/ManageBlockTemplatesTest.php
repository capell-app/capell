<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\BlockTemplates\Pages\ManageBlockTemplates;
use Capell\Core\Models\BlockTemplate;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\CreateAction;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;

use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('block-template');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('lists block templates', function (): void {
    $templates = BlockTemplate::factory()->count(3)->create();

    Livewire::test(ManageBlockTemplates::class)
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->assertCanSeeTableRecords($templates);
});

it('explains what a block template is when none exist yet', function (): void {
    Livewire::test(ManageBlockTemplates::class)
        ->assertSuccessful()
        ->assertCountTableRecords(0)
        ->assertSee(__('capell-admin::generic.no_block_templates'))
        ->assertSee(__('capell-admin::generic.no_block_templates_description'));
});

it('says a search matched nothing instead of first-run guidance when templates exist', function (): void {
    BlockTemplate::factory()->create(['name' => 'Hero banner']);

    Livewire::test(ManageBlockTemplates::class)
        ->searchTable('Herro')
        ->assertCountTableRecords(0)
        ->assertSee(__('capell-admin::generic.no_block_templates_match'))
        ->assertDontSee(__('capell-admin::generic.no_block_templates_description'));
});

it('does not point a user who cannot create templates at the New block template button', function (): void {
    foreach (['ViewAny:BlockTemplate', 'View:BlockTemplate'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    Livewire::actingAs(test()->createUserWithPermission(['ViewAny:BlockTemplate', 'View:BlockTemplate']))
        ->test(ManageBlockTemplates::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.no_block_templates_description_read_only'))
        ->assertDontSee(__('capell-admin::generic.no_block_templates_description'));
});

it('creates block templates with builder block content', function (): void {
    Livewire::test(ManageBlockTemplates::class)
        ->assertSuccessful()
        ->callAction(CreateAction::class, data: [
            'name' => 'Hero Story',
            'description' => 'Reusable hero starter',
            'enabled' => true,
            'blocks' => json_encode([
                [
                    'type' => 'content',
                    'data' => [
                        'content' => '<h2>Hero story</h2>',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ])
        ->assertHasNoActionErrors();

    assertDatabaseHas(BlockTemplate::class, [
        'key' => 'hero_story',
        'name' => 'Hero Story',
        'enabled' => true,
    ]);

    expect(BlockTemplate::query()->where('key', 'hero_story')->sole()->blocks)->toEqual([
        [
            'type' => 'content',
            'data' => [
                'content' => '<h2>Hero story</h2>',
            ],
        ],
    ]);
});

it('gives a new block template a unique key from its name so editors never type one', function (): void {
    BlockTemplate::factory()->create(['name' => 'Hero Story', 'key' => 'hero_story']);

    Livewire::test(ManageBlockTemplates::class)
        ->callAction(CreateAction::class, data: [
            'name' => 'Hero Story',
            'enabled' => true,
            'blocks' => json_encode([['type' => 'content', 'data' => ['content' => '']]], JSON_THROW_ON_ERROR),
        ])
        ->assertHasNoActionErrors();

    expect(BlockTemplate::query()->pluck('key')->all())->toEqualCanonicalizing(['hero_story', 'hero_story_2']);
});

it('never gives a new block template the key of a built-in one or one too long to store', function (string $name, string $expected): void {
    Livewire::test(ManageBlockTemplates::class)
        ->callAction(CreateAction::class, data: [
            'name' => $name,
            'enabled' => true,
            'blocks' => json_encode([['type' => 'content', 'data' => ['content' => '']]], JSON_THROW_ON_ERROR),
        ])
        ->assertHasNoActionErrors();

    expect(BlockTemplate::query()->sole()->key)->toBe($expected);
})->with([
    'built-in section' => ['Content section', 'content_section_2'],
    'built-in stack' => ['Content stack', 'content_stack_2'],
    'long name' => [str_repeat('a', 255), str_repeat('a', 240)],
]);
