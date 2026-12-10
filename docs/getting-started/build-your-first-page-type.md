# Build your first page type

A page type gives editors their own fields and gives the public site its own output. This guide adds a **Service** page type with a **Price** field to a project set up with `capell:install`, as in [Build a client site](build-a-client-site.md). To put your own component on a page, follow [A widget](add-a-widget.md).

`capell:make-blueprint` currently writes only a name and label class, so this guide does not use it.

## 1. Add the editor field

Create `lang/en/service.php`:

```php
<?php

declare(strict_types=1);

return [
    'service' => 'Service',
    'price' => 'Price',
];
```

Create `app/Filament/Configurators/Pages/ServicePageConfigurator.php`:

```php
<?php

declare(strict_types=1);

namespace App\Filament\Configurators\Pages;

use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Override;

final class ServicePageConfigurator extends DefaultPageConfigurator
{
    #[Override]
    protected function getEditFormSchema(Schema $schema): array
    {
        return [
            ...parent::getEditFormSchema($schema),
            Section::make(__('service.service'))->schema([
                TextInput::make('meta.price')->label(__('service.price'))->required()->maxLength(50),
            ]),
        ];
    }
}
```

Add these imports to `app/Providers/AppServiceProvider.php`:

```php
use App\Filament\Configurators\Pages\ServicePageConfigurator;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Facades\CapellAdmin;
```

Then register the configurator in its `boot()` method:

```php
CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
    class: ServicePageConfigurator::class, group: 'Pages', name: 'Service', owner: 'app',
));
```

If the application caches admin configurators, rebuild that cache:

```bash
php artisan capell:admin-clear-cache
php artisan capell:admin-cache-configurators
```

## 2. Create the page type and a page

In Admin, open **Blueprints** and create a page blueprint named **Service**, with key `service`, using the **Service** configurator. [Blueprints](types.md) explains the editor and frontend settings.

Then [create a page](create-your-first-page.md) with that blueprint: name it **Brand Sprint**, use the slug `brand-sprint`, enter `From £4,000` in **Price**, and publish it.

## 3. Pass the value to the public page

Public Blade receives prepared values and never queries models. Pass only the price to the layout, with a render data contributor.

Create `app/Data/ServiceData.php`:

```php
<?php

declare(strict_types=1);

namespace App\Data;

final readonly class ServiceData
{
    public function __construct(public string $price) {}
}
```

Create `app/Support/ServiceRenderDataContributor.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support;

use App\Data\ServiceData;
use Capell\Core\Models\Page;
use Capell\Frontend\Contracts\PublicRenderDataContributor;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\PublicRenderDataCacheDependencyData;
use Capell\Frontend\Data\PublicRenderDataContributionData;
use Capell\Frontend\Data\PublicRenderDataContributionMetadataData;
use LogicException;
use Override;

final class ServiceRenderDataContributor implements PublicRenderDataContributor
{
    #[Override]
    public function key(): string
    {
        return 'service';
    }

    #[Override]
    public function supports(FrontendRenderContextData $context): bool
    {
        return ! $context->isError
            && $context->page instanceof Page
            && $context->page::class === Page::class
            && $context->page->blueprint?->key === 'service';
    }

    #[Override]
    public function cacheDependencyModelTypes(): array
    {
        return [Page::class];
    }

    #[Override]
    public function metadata(FrontendRenderContextData $context): PublicRenderDataContributionMetadataData
    {
        $page = $context->page;

        if (! $page instanceof Page) {
            throw new LogicException('Service data requires a Page context.');
        }

        return new PublicRenderDataContributionMetadataData(
            fingerprint: hash('sha256', $this->price($context)),
            cacheDependencies: [
                PublicRenderDataCacheDependencyData::forModel($page),
            ],
        );
    }

    #[Override]
    public function contribute(FrontendRenderContextData $context): PublicRenderDataContributionData
    {
        return new PublicRenderDataContributionData(new ServiceData($this->price($context)));
    }

    private function price(FrontendRenderContextData $context): string
    {
        $value = data_get($context->page?->meta, 'price');

        return is_string($value) ? $value : '';
    }
}
```

Tag it in the `register()` method of `AppServiceProvider`, with these imports:

```php
use App\Support\ServiceRenderDataContributor;
use Capell\Frontend\Contracts\PublicRenderDataContributor;
```

```php
$this->app->tag([
    ServiceRenderDataContributor::class,
], PublicRenderDataContributor::TAG);
```

In the application-owned Blade layout your pages use, add this beside the page content. If the layout comes from an installed theme, register an application-owned view first, as [Display it in your layout](add-a-custom-page-field.md#4-display-it-in-your-layout) explains:

```blade
@php ($service = $publicRenderData->extensionData('service'))

@if ($service !== null && $service->price !== '')
    <p class="price">{{ __('service.price') }}: {{ $service->price }}</p>
@endif
```

[Add a custom field to a page](add-a-custom-page-field.md#3-prepare-the-public-value) explains the contributor's cache declarations.

## 4. Check it

```bash
php artisan serve
```

Open `/brand-sprint` and confirm the price appears. In Admin, open **Pages**, edit **Brand Sprint**, change **Price** and save. Reload the public page in a private window and confirm the new price.

## 5. Choose how to store other fields

**Price** above is a plain value in the page's `meta` column, edited through a configurator. To add a field to an existing page type without replacing its editor, follow [Add a custom field to a page](add-a-custom-page-field.md), which adds **Client name** to a case study with a schema extender. [Choose a custom-field approach](../packages/custom-page-fields.md) compares configurators, schema extenders, metadata, typed properties, related models and component fields, with real extension examples.

A page type here is a blueprint on ordinary Page records. Registering a new model subject with `BlueprintSubjectDescriptorData` and `BlueprintSubjectRegistry` is a different, larger step that a website-specific field does not need.

## Related guides

- [A widget](add-a-widget.md)
- [Build a client site](build-a-client-site.md)
