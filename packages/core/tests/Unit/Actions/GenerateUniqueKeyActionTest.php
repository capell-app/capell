<?php

declare(strict_types=1);

use Capell\Core\Actions\GenerateUniqueKeyAction;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Theme;
use Illuminate\Support\Facades\Validator;

it('makes the key of a model from its name, and another one when that is taken', function (): void {
    $theme = Theme::factory()->make(['name' => 'Oak Stoves']);

    expect(GenerateUniqueKeyAction::run($theme))->toBe('oak-stoves');

    Theme::factory()->createOne(['key' => 'oak-stoves']);

    expect(GenerateUniqueKeyAction::run($theme))->toBe('oak-stoves-2');
});

it('gives a copy a key that a form accepts, and counts on from the last one', function (): void {
    foreach (['default', 'default-2', 'page-404'] as $key) {
        Layout::factory()->createOne(['name' => $key, 'key' => $key]);
    }

    $keys = array_map(
        static fn (string $name): string => GenerateUniqueKeyAction::run(Layout::factory()->make(['name' => $name])),
        ['Default', 'Default (2)', 'Page 404', 'Landing'],
    );

    expect($keys)->toBe(['default-3', 'default-3', 'page-405', 'landing'])
        ->and(Validator::make(['keys' => $keys], ['keys.*' => ['alpha_dash:ascii']])->passes())->toBeTrue();
});

it('passes over the key of a deleted record, which still holds it', function (): void {
    Layout::factory()->createOne(['name' => 'default', 'key' => 'default']);
    Layout::factory()->createOne(['name' => 'default-2', 'key' => 'default-2'])->delete();

    expect(GenerateUniqueKeyAction::run(Layout::factory()->make(['name' => 'Default'])))->toBe('default-3');
});
