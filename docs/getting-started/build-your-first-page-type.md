# Build your first page type

A page type gives editors their own fields and gives the public site its own output. This guide adds a **Service** page type with a **Price** field to a [starter-kit project](build-a-client-site.md). To put your own component on a page, follow [A widget](add-a-widget.md). The starter kit's published smoke test applies the Service steps to a new project and requests the page anonymously.

`capell:make-blueprint` currently writes only a name and label class, so this guide does not use it.

## 1. Seed the page

In `app/Actions/SeedStarterSiteAction.php`, add the page to the list:

```php
['service', 'Brand Sprint', '/services/brand-sprint', 'service_title', 'service_summary'],
```

In the same file, choose its editor and starting values:

```php
'admin' => ['configurator' => match ($key) {
    'case-study' => 'CaseStudy',
    'service' => 'Service',
    default => 'Default',
}],
```

```php
'meta' => match ($key) {
    'case-study' => ['client' => 'Field Notes', 'year' => '2026'],
    'service' => ['price' => 'From £4,000'],
    default => [],
},
```

Add its text to `lang/en/starter.php`:

```php
'service' => 'Service',
'price' => 'Price',
'service_title' => 'Brand Sprint',
'service_summary' => 'Two weeks to a clearer brand.',
```

## 2. Add the editor field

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
            Section::make(__('starter.service'))->schema([
                TextInput::make('meta.price')->label(__('starter.price'))->required()->maxLength(50),
            ]),
        ];
    }
}
```

Add this import to `app/Providers/AppServiceProvider.php`:

```php
use App\Filament\Configurators\Pages\ServicePageConfigurator;
```

Then register the configurator in its `boot()` method, beside the case study configurator:

```php
CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
    class: ServicePageConfigurator::class, group: 'Pages', name: 'Service', owner: 'app',
));
```

## 3. Pass the value to the public page

Public Blade receives hydrated values and never queries models. In `contribute()` in `app/Support/StudioRenderDataContributor.php`, add:

```php
'price' => $context->page->meta['price'] ?? '',
```

In `resources/views/capell/themes/capell-app/studio/layout.blade.php`, add this above the contact form condition:

```blade
@if($studio->kind === 'service')
    <p class="price">{{ __('starter.price') }}: {{ $studio->price }}</p>
@endif
```

## 4. Run setup and check it

Setup is safe to repeat. It keeps edited content and creates what is missing.

```bash
composer run setup
php artisan serve
```

Open `/services/brand-sprint`. In Admin, open **Pages**, edit **Brand Sprint**, change **Price** and save. Reload the public page in a private window and confirm the new price.

## 5. Choose how to store other fields

**Price** above is a plain value in the page's `meta` column, edited through a configurator. To add a field to an existing page type without replacing its editor, follow [Add a custom field to a page](add-a-custom-page-field.md), which adds **Client name** to a case study with a schema extender. [Choose a custom-field approach](../packages/custom-page-fields.md) compares configurators, schema extenders, metadata, typed properties, related models and component fields, with real extension examples.

The starter kit already includes a case-study page type with client and year fields. Inspect that implementation before adding a second client field.

A page type here is a blueprint on ordinary Page records. Registering a new model subject with `BlueprintSubjectDescriptorData` and `BlueprintSubjectRegistry` is a different, larger step that a website-specific field does not need.

## Related guides

- [A widget](add-a-widget.md)
- [Build a client site](build-a-client-site.md)
