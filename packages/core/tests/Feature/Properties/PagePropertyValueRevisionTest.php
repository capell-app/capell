<?php

declare(strict_types=1);

use Capell\Core\Actions\Properties\SetPagePropertyValuesAction;
use Capell\Core\Data\Properties\PropertyValueData;
use Capell\Core\Enums\PropertyType;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Serializers\PageStateSerializer;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;

function attachTextPropertyToPage(Page $page, string $key = 'headline'): void
{
    $blueprint = Blueprint::query()->findOrFail($page->blueprint_id);
    $set = PropertySet::factory()->create(['key' => 'test.article']);
    PropertyDefinition::factory()->create([
        'property_set_id' => $set->id,
        'key' => $key,
        'type' => PropertyType::Text,
    ]);
    BlueprintPropertySet::factory()->create(['blueprint_id' => $blueprint->id, 'property_set_id' => $set->id]);
}

it('captures property values as part of the page state snapshot', function (): void {
    $page = Page::factory()->create();
    attachTextPropertyToPage($page);

    SetPagePropertyValuesAction::run($page, [
        new PropertyValueData(propertyKey: 'headline', type: PropertyType::Text, value: 'Original headline'),
    ]);

    $serializer = resolve(PageStateSerializer::class);
    $captured = $serializer->capture($page->fresh());

    expect($captured['propertyValues'])->toHaveCount(1)
        ->and($captured['propertyValues'][0]['value_text'])->toBe('Original headline');
});

it('restores property values on rollback, event-silently', function (): void {
    $page = Page::factory()->create();
    attachTextPropertyToPage($page);

    SetPagePropertyValuesAction::run($page, [
        new PropertyValueData(propertyKey: 'headline', type: PropertyType::Text, value: 'Version one'),
    ]);

    $serializer = resolve(PageStateSerializer::class);
    $captured = $serializer->capture($page->fresh());

    SetPagePropertyValuesAction::run($page->fresh(), [
        new PropertyValueData(propertyKey: 'headline', type: PropertyType::Text, value: 'Version two'),
    ]);

    expect(PagePropertyValue::query()->where('page_id', $page->id)->first()?->value_text)->toBe('Version two');

    $serializer->restore($page->fresh(), $captured);

    expect(PagePropertyValue::query()->where('page_id', $page->id)->first()?->value_text)->toBe('Version one');
});

it('keeps the property values when those of the version belong to translations that are gone, and says so first', function (): void {
    $page = Page::factory()->create();
    attachTextPropertyToPage($page);
    PropertyDefinition::factory()->create([
        'property_set_id' => PropertySet::query()->where('key', 'test.article')->sole()->id,
        'key' => 'teaser',
        'type' => PropertyType::Text,
        'localised' => true,
    ]);
    $language = Language::factory()->createOne();
    $setValues = static fn (string $headline, string $teaser, Translation $translation): mixed => SetPagePropertyValuesAction::run($page->fresh(), [
        new PropertyValueData(propertyKey: 'headline', type: PropertyType::Text, value: $headline),
        new PropertyValueData(propertyKey: 'teaser', type: PropertyType::Text, value: $teaser, translationId: $translation->id),
    ]);

    $translation = Translation::factory()->translatable($page)->language($language)->createOne(['title' => 'Title one']);
    $setValues('Version one', 'Teaser one', $translation);
    RecordPageVersionAction::run($page->fresh(), PageVersionSource::Edit);
    $version = resolve(RollbackService::class)->currentVersion($page->uuid);

    // Publishing a staged copy puts the copy's translations in place of the page's own.
    $translation->forceDelete();
    $setValues('Version two', 'Teaser two', Translation::factory()->translatable($page)->language($language)->createOne(['title' => 'Title two']));

    $preview = BuildRollbackPreviewAction::run($page->fresh(), $version);
    ApplyRollbackAction::run($page->fresh(), $version);

    expect(array_column($preview->issues, 'message'))->toBe(['The property values stay as they are now, because some of them belong to one language and cannot be brought back with this version.'])
        ->and(array_column($preview->fields, 'path'))->not->toContain('propertyValues')
        ->and($page->translations()->sole()->title)->toBe('Title one')
        ->and(PagePropertyValue::query()->where('page_id', $page->id)->pluck('value_text')->all())
        ->toEqualCanonicalizing(['Version two', 'Teaser two']);
});

it('brings back the words of a version that names a term deleted for good, keeps the property values and says so first', function (): void {
    $page = Page::factory()->create();
    attachTextPropertyToPage($page);
    $topic = PropertyDefinition::factory()->create([
        'property_set_id' => PropertySet::query()->where('key', 'test.article')->sole()->id,
        'key' => 'topic',
        'type' => PropertyType::TermReference,
    ]);
    $translation = Translation::factory()->translatable($page)->language(Language::factory()->createOne())->createOne(['title' => 'Title one']);
    SetPagePropertyValuesAction::run($page->fresh(), [
        new PropertyValueData(propertyKey: 'headline', type: PropertyType::Text, value: 'Version one'),
    ]);

    // The version as History holds it once the term is gone: only the number of the term is left.
    $state = resolve(PageStateSerializer::class)->capture($page->fresh());
    $state['propertyValues'][] = [...$state['propertyValues'][0], 'property_definition_id' => $topic->id, 'value_text' => null, 'term_id' => (int) Term::query()->max('id') + 1000];
    resolve(PageVersionContext::class)->recordingFor($page, static fn (): PageAggregate => PageAggregate::retrieve($page->uuid)->recordRevision($state)->persist());
    $version = resolve(RollbackService::class)->currentVersion($page->uuid);

    $translation->forceFill(['title' => 'Title two'])->save();
    SetPagePropertyValuesAction::run($page->fresh(), [
        new PropertyValueData(propertyKey: 'headline', type: PropertyType::Text, value: 'Version two'),
    ]);

    $preview = BuildRollbackPreviewAction::run($page->fresh(), $version);
    ApplyRollbackAction::run($page->fresh(), $version);

    expect(array_column($preview->issues, 'code'))->toContain('version_property_values_gone')
        ->and($page->translations()->sole()->title)->toBe('Title one')
        ->and(PagePropertyValue::query()->where('page_id', $page->id)->pluck('value_text')->all())->toBe(['Version two']);
});
