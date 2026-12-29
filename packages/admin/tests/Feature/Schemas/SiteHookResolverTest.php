<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Schemas;

use Capell\Admin\Contracts\Extenders\SiteSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Enums\SiteCreateWizardHookEnum;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('shows the fields of a tagged extender around the site title, each where its hook says', function (): void {
    // Create an on-the-fly extender implementing the SiteSchemaExtender contract
    $extender = new class implements SiteSchemaExtender
    {
        public function extendTranslationComponentsForHook(Schema $schema, PageTranslationSchemaHookEnum $hook): array
        {
            return match ($hook) {
                PageTranslationSchemaHookEnum::BeforeTitle => [Textarea::make('site-hook-before')->label('Field before the heading')],
                PageTranslationSchemaHookEnum::AfterTitle => [Textarea::make('site-hook-after')->label('Field after the heading')],
                default => [],
            };
        }

        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $schema, array $tabs): array
        {
            return $tabs;
        }

        public function extendSiteMetaDetailsComponents(Schema $schema, array $components): array
        {
            return $components;
        }

        public function extendCreateWizardComponentsForHook(Schema $schema, SiteCreateWizardHookEnum $hook): array
        {
            return [];
        }
    };

    // Bind the anonymous extender instance to the container under the interface
    // then tag the interface so Laravel's container can resolve tagged services.
    $this->app->instance(SiteSchemaExtender::class, $extender);
    $this->app->tag([SiteSchemaExtender::class], SiteSchemaExtender::TAG);

    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->createOne();

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeHtmlInOrder([
            'Field before the heading',
            __('capell-admin::form.title'),
            'Field after the heading',
        ]);
});
