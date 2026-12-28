<?php

declare(strict_types=1);

use Capell\Core\Data\BlueprintSubjectDescriptorData;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Capell\Core\Support\Creator\BlueprintCreator;
use Pest\Expectation;

// The registry is a container singleton frozen at boot, so tests that need an
// unfrozen one swap a fresh instance in. Restoration must happen even when the
// test fails part-way, or the swapped registry leaks into later tests.
beforeEach(function (): void {
    $this->originalSubjectRegistry = resolve(BlueprintSubjectRegistry::class);
});

afterEach(function (): void {
    app()->instance(BlueprintSubjectRegistry::class, $this->originalSubjectRegistry);
});

it('creates core page types with editor-facing descriptions', function (): void {
    resolve(BlueprintCreator::class)->createPageTypes();

    $descriptions = Blueprint::query()
        ->where('type', BlueprintSubjectEnum::Page->value)
        ->pluck('admin', 'key')
        ->map(fn (?array $admin): ?string => $admin['notes'] ?? null)
        ->all();

    expect($descriptions)->toMatchArray([
        PageTypeEnum::Default->value => __('capell::type.default_page_description'),
        PageTypeEnum::Home->value => __('capell::type.home_page_description'),
        PageTypeEnum::Maintenance->value => __('capell::type.maintenance_page_description'),
        PageTypeEnum::NotFound->value => __('capell::type.error_page_description'),
        PageTypeEnum::System->value => __('capell::type.system_page_description'),
    ])->each(static fn (Expectation $description): mixed => $description->toBeString()->not->toContain('::'));
});

it('creates core site theme and navigation types with editor-facing descriptions', function (): void {
    $creator = resolve(BlueprintCreator::class);

    $siteType = $creator->createSiteType();
    $themeType = $creator->createThemeType();
    $navigationType = $creator->createNavigationType();
    $siteAdmin = $siteType->admin ?? [];
    $themeAdmin = $themeType->admin ?? [];
    $navigationAdmin = $navigationType->admin ?? [];

    expect($siteAdmin['notes'] ?? null)->toBe(__('capell::type.default_site_description'))->not->toContain('::')
        ->and($themeAdmin['notes'] ?? null)->toBe(__('capell::type.default_theme_description'))->not->toContain('::')
        ->and($navigationType->name)->toBe('Navigation')
        ->and($navigationAdmin['notes'] ?? null)->toBe(__('capell::type.navigation_description'))->not->toContain('::');
});

it('creates a generic default blueprint for a subject without a schema seeder', function (): void {
    $registry = new BlueprintSubjectRegistry;
    $registry->register(new BlueprintSubjectDescriptorData(
        key: 'vendor.editorial.collection',
        label: 'Collection',
        modelClass: Page::class,
        ownerPackage: 'vendor/editorial',
    ));
    app()->instance(BlueprintSubjectRegistry::class, $registry);

    new BlueprintCreator($registry)->create('vendor.editorial.collection');

    $blueprint = Blueprint::query()
        ->where('type', 'vendor.editorial.collection')
        ->where('key', 'default')
        ->first();

    expect($blueprint)->not->toBeNull()
        ->and($blueprint?->name)->toBe('Default')
        ->and($blueprint?->default)->toBeTrue();
});
