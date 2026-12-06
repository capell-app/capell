<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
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

it('shows the hero on for an older page and stores nothing until someone switches it off', function (): void {
    // Themes show the hero when no choice was ever stored, so the switch must say so.
    $page = Page::factory()->withTranslations()->createOne(['meta' => []]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSchemaStateSet(['meta.show_hero' => true])
        ->assertFormFieldVisible('meta.hero_style')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->not->toHaveKey('show_hero');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['meta.show_hero' => false])
        ->assertFormFieldHidden('meta.hero_style')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->toHaveKey('show_hero', false);
});

it('keeps the layout select but hides an extension layout editor while no layout is chosen', function (): void {
    $extender = new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            // Mirrors an extension tab that hides itself without a layout.
            $tabs[] = Tab::make(__('capell-admin::tab.layout'))
                ->visible(fn (Get $get): bool => filled($get('layout_id')))
                ->schema([Text::make('Extension layout editor')]);

            return $tabs;
        }

        public function extendTranslationComponentsForHook(Schema $configurator, PageTranslationSchemaHookEnum $hook): array
        {
            return [];
        }

        public function extendSidebarComponents(Schema $configurator): array
        {
            return [];
        }
    };
    app()->instance($extender::class, $extender);
    app()->tag([$extender::class], PageSchemaExtender::TAG);

    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldVisible('layout_id')
        ->assertSeeText('Extension layout editor')
        ->fillForm(['layout_id' => null])
        ->assertFormFieldVisible('layout_id')
        ->assertDontSeeText('Extension layout editor');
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
