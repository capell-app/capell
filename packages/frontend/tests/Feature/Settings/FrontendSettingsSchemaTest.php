<?php

declare(strict_types=1);

use Capell\Admin\Tests\Fixtures\Livewire;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Frontend\Filament\Settings\FrontendSettingsSchema;
use Capell\Frontend\Settings\FrontendSettings;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

uses(CreatesAdminUser::class)
    ->group('frontend', 'settings');

it('registers frontend settings schema in registry', function (): void {
    $registry = resolve(SettingsSchemaRegistry::class);

    expect($registry->hasGroup('frontend'))->toBeTrue()
        ->and($registry->getSettingsClass('frontend'))->toBe(FrontendSettings::class)
        ->and($registry->getSchemas('frontend'))->toHaveKey('FrontendSettingsSchema');
});

it('frontend settings fields are grouped inside contained sections', function (): void {
    $components = frontendSettingsForm()->getComponents(withHidden: true);

    // The contract is the SHAPE, not the count: nothing may sit loose at the top
    // level, every top-level element is a contained Section, and each section
    // actually holds something. Asserting those directly means adding a section
    // for a genuinely new topic does not require editing this test, while a
    // field escaping to the top level still fails it.
    expect($components)->not->toBeEmpty();

    foreach ($components as $component) {
        // A field that escaped to the top level fails right here.
        throw_unless($component instanceof Section, RuntimeException::class, 'A field stands outside the sections.');
        expect($component->isContained())->toBeTrue();
        expect($component->getChildSchema()?->getFlatFields(withHidden: true))->not->toBeEmpty();
    }
});

it('frontend settings start with no scheduled publication checkpoint', function (): void {
    expect(resolve(FrontendSettings::class)->scheduled_publication_invalidation_checkpoint)->toBeNull();
});

it('does not overwrite an existing scheduled publication checkpoint when its migration is rerun', function (): void {
    $settings = resolve(FrontendSettings::class);
    $settings->scheduled_publication_invalidation_checkpoint = '2026-07-29T12:00:00+00:00';
    $settings->save();

    $migration = require dirname(__DIR__, 3)
        . '/database/settings/2026_07_29_000001_add_scheduled_publication_invalidation_checkpoint.php';
    $migration->up();

    expect($settings->refresh()->scheduled_publication_invalidation_checkpoint)
        ->toBe('2026-07-29T12:00:00+00:00');
});

it('frontend settings no longer offer switches that change nothing or have only one sensible value', function (): void {
    $names = frontendSettingNames(frontendSettingsForm());

    expect($names)->toContain('minify_html', 'visitor_language_detection');

    foreach (['enable_static_generation', 'custom_error_page_enabled', 'custom_maintenance_page_enabled', 'cache_enabled', 'cache_ttl', 'generate_sitemap'] as $deleted) {
        expect($names)->not->toContain($deleted)
            ->and(property_exists(FrontendSettings::class, $deleted))->toBeFalse();
    }
});

it('frontend settings keep HTML minifying under a collapsed Advanced section', function (): void {
    // The admin Settings screen finds its Advanced section by this key.
    $advanced = collect(frontendSettingsForm()->getComponents(withHidden: true))
        ->whereInstanceOf(Section::class)
        ->sole(fn (Section $component): bool => $component->getKey(isAbsolute: false) === 'advanced');

    expect($advanced->isCollapsed())->toBeTrue()
        ->and(frontendSettingNames($advanced->getChildSchema()))->toBe(['minify_html']);
});

/** The settings form as a screen builds it. */
function frontendSettingsForm(): Schema
{
    $form = Schema::make(Livewire::make())->statePath('data');

    return $form->components(FrontendSettingsSchema::make($form));
}

/** @return list<string> */
function frontendSettingNames(?Schema $form): array
{
    return array_values(array_map(static fn (Field $field): string => $field->getName(), $form?->getFlatFields(withHidden: true) ?? []));
}
