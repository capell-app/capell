# A widget

Put your own Blade component on a page. This is the fourth getting-started page: [install](install.md), [first page](create-your-first-page.md), [your theme](your-theme.md), **a widget**, [go live](go-live.md).

The record below places the widget in your site's default layout.

Widgets need the Layout Builder package. The `client` site type in [`capell:install`](install.md) adds it. If `composer show capell-app/layout-builder` finds nothing, install it first:

```bash
composer require capell-app/layout-builder
php artisan capell:package-cache:clear
php artisan capell:extension-install capell-app/layout-builder
```

Three things connect a widget: a Blade component, a renderable registered under a key, and a widget record that names that key. The layout must also print its containers.

Create the Blade component `resources/views/components/widgets/project-note.blade.php`. The renderable's `blade` value is a component name, so the file belongs under `components`:

```blade
<p class="project-note">Talk to us about a similar project.</p>
```

Add these imports to `app/Providers/AppServiceProvider.php`:

```php
use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Support\Renderables\RenderableRegistry;
```

Then register the renderable in its `boot()` method:

```php
app(RenderableRegistry::class)->register(new RenderableDefinitionData(
    key: 'project-note',
    type: 'layout-widget',
    blade: 'widgets.project-note',
));
```

Create the widget record and place it in the `main` container of the default layout:

```bash
php artisan tinker --execute='
$blueprint = Capell\Core\Models\Blueprint::firstOrCreate(["key" => "note", "type" => Capell\LayoutBuilder\Enums\LayoutTypeEnum::Widget->value], ["name" => "Note", "default" => true]);
$widget = Capell\LayoutBuilder\Models\Widget::firstOrCreate(["key" => "project-note"], ["name" => "Project note", "blueprint_id" => $blueprint->id, "status" => true]);
$widget->update(["component" => "project-note"]);
$layout = Capell\Core\Models\Layout::query()->default()->firstOrFail();
$containers = $layout->containers ?? [];
$placed = collect($containers["main"]["widgets"] ?? [])->contains(fn ($item) => ($item["widget_key"] ?? null) === "project-note");
if (! $placed) {
    $containers["main"]["widgets"][] = ["widget_key" => "project-note"];
    $layout->update(["containers" => $containers]);
}
'
php artisan cache:clear
```

Reload `/` and confirm the note appears. The placement is safe to run again, because it adds the widget only when the layout does not already contain it. To use another layout, replace `default()->firstOrFail()` with `where("key", "your-layout")->firstOrFail()`.

If the note does not appear, the layout view does not print its containers. In your application-owned layout view, add this inside `<main id="main">`. If the layout comes from an installed theme, register an application-owned view first, as [Display it in your layout](add-a-custom-page-field.md#4-display-it-in-your-layout) explains:

```blade
<x-capell-layout-builder::layout.area :layout="$layout" :public-render-data="$publicRenderData" />
```

## Next steps

- [Go live](go-live.md) puts the site on a domain.

Dive deeper (optional): [Widget registration](../frontend/widget-registration.md), [Build a page](building-pages.md).
