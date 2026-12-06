<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('saves the page image source from the editor sidebar context', function (): void {
    $page = Page::factory()
        ->withTranslations()
        ->createOne([
            'meta' => [
                'image_source' => [
                    'type' => 'url',
                    'url' => 'https://images.unsplash.com/photo-1497366754035-f200968a6e72',
                ],
            ],
        ]);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSchemaStateSet(function (array $state): array {
            expect(data_get($state, 'meta.image_source.type'))->toBe('url')
                ->and(data_get($state, 'meta.image_source.url'))->toBe('https://images.unsplash.com/photo-1497366754035-f200968a6e72');

            return [];
        })
        ->fillForm([
            'meta' => [
                'image_source' => [
                    'type' => 'url',
                    'url' => 'https://images.unsplash.com/photo-1500530855697-b586d89ba3ee',
                ],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(data_get($page->refresh()->meta, 'image_source'))->toMatchArray([
        'type' => 'url',
        'url' => 'https://images.unsplash.com/photo-1500530855697-b586d89ba3ee',
    ]);
});

it('shows the editor as tabs with only the essentials in the sidebar', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText([
            __('capell-admin::tab.content'),
            __('capell-admin::tab.seo'),
            __('capell-admin::tab.layout'),
            __('capell-admin::tab.advanced'),
            __('capell-admin::form.parent_page'),
            __('capell-admin::form.page_template'),
            __('capell-admin::form.add_hero'),
        ])
        ->assertDontSeeText([
            __('capell-admin::generic.page_configuration'),
            __('capell-admin::generic.page_context'),
            __('capell-admin::form.hero_settings'),
        ]);
});

it('keeps the hero off and the page unchanged when a page without hero text is saved', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['meta' => []]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSchemaStateSet(['meta.show_hero' => false])
        ->assertFormFieldHidden('meta.hero_style')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->not->toHaveKey('show_hero');
});

it('switches the hero on for an older page that already has hero text', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['meta' => []]);
    $translation = $page->translations()->firstOrFail();
    $translation->update(['meta' => [...($translation->meta ?? []), 'hero' => '<p>Welcome</p>']]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSchemaStateSet(['meta.show_hero' => true])
        ->assertFormFieldVisible('meta.hero_style')
        ->fillForm(['meta.show_hero' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->toHaveKey('show_hero', false);
});

it('reveals the hero options when the hero is added', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['meta' => ['show_hero' => false]]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldHidden('meta.hero_style')
        ->fillForm(['meta.show_hero' => true])
        ->assertFormFieldVisible('meta.hero_style')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->toHaveKey('show_hero', true);
});
