# A widget

Put your own Blade component on a page. This is the fourth getting-started page: [install](install.md), [first page](create-your-first-page.md), [your theme](your-theme.md), **a widget**, [go live](go-live.md).

The record below places the widget in your site's default layout.

Widgets need the Layout Builder package. Every site type in [`capell:install`](install.md) adds it. If `composer show capell-app/layout-builder` finds nothing, install it first:

```bash
composer require capell-app/layout-builder
php artisan capell:package-cache:clear
php artisan capell:extension-install capell-app/layout-builder
```

Three things connect a widget: a Blade component, a renderable registered under a key, and a widget record that names that key. The layout must also print its containers.

Create the first two with one command:

<!-- capell-docs-commands: optional-package -->

```bash
php artisan capell:make:widget ProjectNote
```

It writes:

- `resources/views/components/widgets/project-note.blade.php`, the component you edit.
- `app/Providers/Widgets/ProjectNoteWidgetServiceProvider.php`, which registers the renderable `widgets.project-note`, and adds it to `bootstrap/providers.php`.
- `tests/Feature/Widgets/ProjectNoteWidgetTest.php`, which renders the component.

It also prints a seeder snippet for the widget record. Edit the component to say what you want. Keep the class and the name, which the generated test looks for:

```blade
<div class="capell-layout-widget capell-layout-widget-project-note">
    {{ $widget->name ?? 'ProjectNote' }}
    <p>Talk to us about a similar project.</p>
</div>
```

Create the widget record, as the printed snippet does, and place it in the `main` container of the default layout:

```bash
php artisan tinker --execute='
$blueprint = Capell\Core\Models\Blueprint::firstOrCreate(["key" => "project-note", "type" => Capell\LayoutBuilder\Enums\LayoutTypeEnum::Widget->value], ["name" => "Project Note", "status" => true]);
$widget = Capell\LayoutBuilder\Models\Widget::firstOrCreate(["key" => "project-note"], ["name" => "Project Note", "blueprint_id" => $blueprint->id, "status" => true]);
$widget->update(["component" => "widgets.project-note"]);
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

Reload a page that uses the default layout, such as the one you made in [Create your first page](create-your-first-page.md), and confirm the note appears. The home page uses its own Home layout, so it does not change. The placement is safe to run again, because it adds the widget only when the layout does not already contain it. To use another layout, replace `default()->firstOrFail()` with `where("key", "your-layout")->firstOrFail()`.

If the note does not appear, check the application log: a widget whose renderable is not registered is left off the page and logged. Otherwise the layout view does not print its containers. In your application-owned layout view, add this inside `<main id="main">`. If the layout comes from an installed theme, register an application-owned view first, as [Display it in your layout](add-a-custom-page-field.md#4-display-it-in-your-layout) explains:

```blade
<x-capell-layout-builder::layout.area :layout="$layout" :public-render-data="$publicRenderData" />
```

## Next steps

- [Go live](go-live.md) puts the site on a domain.

Dive deeper (optional): [Widget registration](../frontend/widget-registration.md), [Build a page](building-pages.md).
