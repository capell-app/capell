<?php

declare(strict_types=1);

use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\BlueprintSchemaSnapshot;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Tests\Support\MySqlKeyOrder;

it('answers again whether a site type and a default exist once a blueprint is saved, deleted or restored', function (): void {
    $answers = static fn (): array => [CapellCoreHelper::hasSiteType(), CapellCoreHelper::modelDefaultExists(Blueprint::class)];

    expect($answers())->toBe([false, false]);

    $blueprint = Blueprint::factory()->site()->default()->createOne();
    expect($answers())->toBe([true, true]);

    $blueprint->update(['default' => false]);
    expect($answers())->toBe([true, false]);

    $blueprint->delete();
    expect($answers())->toBe([false, false]);

    $blueprint->restore();
    expect($answers())->toBe([true, false]);
});

it('captures blueprint schema before schema metadata changes', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne([
        'admin' => [
            'configurator' => 'Default',
            'type_configurator' => 'Page',
        ],
        'meta' => [
            'content_structure' => 'advanced',
            'cache_time' => 'hour',
        ],
    ]);

    $adminBefore = $blueprint->getRawOriginal('admin');
    $metaBefore = $blueprint->getRawOriginal('meta');
    $typeBefore = $blueprint->getRawOriginal('type');

    $blueprint->update([
        'admin' => [
            'configurator' => 'LandingPage',
            'type_configurator' => 'Page',
        ],
        'meta' => [
            'content_structure' => 'layout_builder',
            'cache_time' => 'hour',
        ],
    ]);

    $snapshot = BlueprintSchemaSnapshot::query()
        ->where('blueprint_id', $blueprint->getKey())
        ->sole();

    expect($snapshot->reason)->toBe('blueprint_schema_update')
        ->and($snapshot->blueprint_key)->toBe($blueprint->key)
        ->and($snapshot->blueprint_type)->toBe(BlueprintSubjectEnum::Page->value)
        ->and($snapshot->admin_before)->toBe($adminBefore)
        ->and($snapshot->meta_before)->toBe($metaBefore)
        ->and($snapshot->type_before)->toBe($typeBefore)
        ->and($snapshot->metadata)->toBe(['changed' => ['admin', 'meta']]);
});

it('does not capture blueprint schema for non-schema updates', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne();

    $blueprint->update(['name' => 'Renamed type']);

    expect(BlueprintSchemaSnapshot::query()->where('blueprint_id', $blueprint->getKey())->count())->toBe(0);
});

it('does not capture blueprint schema when only role restrictions are cleaned up', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne([
        'admin' => [
            'configurator' => 'Default',
        ],
    ]);

    $blueprint->update([
        'admin' => [
            'configurator' => 'Default',
            'role_restrictions' => [],
        ],
    ]);

    expect(BlueprintSchemaSnapshot::query()->where('blueprint_id', $blueprint->getKey())->count())->toBe(0);
});

it('does not capture blueprint schema when a form sends the stored settings back in another order', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne(['admin' => ['type_configurator' => 'Page', 'configurator' => 'Default']]);
    MySqlKeyOrder::store('blueprints', 'admin', $blueprint->getKey());

    $blueprint->refresh()->update(['admin' => ['type_configurator' => 'Page', 'configurator' => 'Default'], 'name' => 'Renamed']);

    expect(BlueprintSchemaSnapshot::query()->where('blueprint_id', $blueprint->getKey())->count())->toBe(0);
});
