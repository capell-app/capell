# Frontend Extensions

Register package CSS, JavaScript, Vite entries, CDN resources, and npm dependencies through the canonical [Frontend Resources guide](../../packages/frontend/docs/frontend-resources.md).

![Capell navigation list](../images/generated/admin/navigation-list.png)

Frontend packages should register behaviour through [render hooks](../../packages/frontend/docs/extending-render-hooks.md), route/path registries, Blade components, Livewire components, Inertia components, vendor assets, cache dependencies, and explicit package registries.

If the package needs in-page editing, do not put editor metadata in its views. Register editable regions with `capell-app/frontend-authoring` so the admin-only beacon can add controls after the page has loaded.

## Render Hooks

Use `RenderHookRegistry` for injected HTML:

```php
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\RenderHookRegistry;

resolve(RenderHookRegistry::class)->register(
    RenderHookLocation::HeadClose,
    fn (): string => view('capell-example::head.tags')->render(),
);
```

Use render hooks for SEO tags, consent-aware analytics snippets, public theme fragments, and other output that genuinely belongs in the rendered page.

Do not use render hooks to add authoring buttons, hidden model IDs, field paths, selectors, signed edit URLs, or other editor state to public HTML. Cached HTML must stay safe for anonymous and non-admin visitors.

## Assets

Register package Tailwind sources or imports when package views contain classes that must be compiled. Put `RegistersTailwindAssets` on the package's service provider: Capell asks each provider for them when it writes the stylesheet, and reads nothing that was registered elsewhere.

Use `TailwindAssetsRegistry` for source files, imports, plugins, and theme colors. Use `FrontendResourceRegistry` groups or tagged `FrontendResourceContributor` implementations for runtime CSS, JavaScript, preload, and lazy asset delivery.

```php
use Capell\Core\Contracts\RegistersTailwindAssets;
use Capell\Core\Support\Tailwind\TailwindAssetsRegistry;
use Illuminate\Support\ServiceProvider;

final class ExampleFrontendServiceProvider extends ServiceProvider implements RegistersTailwindAssets
{
    public function registerTailwindAssets(TailwindAssetsRegistry $registry): void
    {
        $registry->registerSource(__DIR__ . '/../resources/views/**/*.blade.php', 'capell-example');
    }
}
```

## Widget Resources, Presentation, And Interactions

Frontend widgets can register runtime resource groups, type-level presentation defaults, and default interaction triggers through `LayoutWidgetRegistry::registerDefinition()`.

Use this split when building package widgets:

| Data                         | Purpose                                                               |
| ---------------------------- | --------------------------------------------------------------------- |
| Normal widget `data`         | Content props the widget component needs.                             |
| `data.__capell.presentation` | Instance-level delivery and display overrides.                        |
| `data.__capell.interactions` | Public trigger definitions.                                           |
| Widget definition defaults   | Package-owned defaults for presentation, resources, and interactions. |

Public rendering strips `__capell` before passing props to the widget component. Keep component data focused on what the widget displays; keep runtime behaviour in Capell metadata. For [Inertia widgets](../getting-started/inertia-widgets.md), register `LayoutWidgetDefinitionData::frontendInertia()` with a stable public server component name that the active Vue or React adapter can resolve.

Use `FrontendResourceRegistry` for widget CSS and JavaScript that should only load when a widget appears on the page:

```php
use Capell\LayoutBuilder\Data\LayoutWidgets\LayoutWidgetDefinitionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Enums\PresentationLoadingStrategy;
use Capell\Frontend\Data\Assets\FrontendResourceGroupData;
use Capell\Frontend\Data\Assets\ViteResourceSourceData;
use Capell\LayoutBuilder\Support\LayoutWidgets\LayoutWidgetRegistry;
use Capell\Frontend\Support\Assets\FrontendResourceRegistry;

public function boot(FrontendResourceRegistry $resources, LayoutWidgetRegistry $widgets): void
{
    $resources->register(new FrontendResourceGroupData(
        key: 'example.carousel',
        label: 'Carousel',
        package: 'vendor/example',
        resources: [
            FrontendResourceData::style(
                handle: 'vendor/example:style',
                package: 'vendor/example',
                source: new ViteResourceSourceData('resources/css/carousel.css', 'vendor/example'),
            ),
            FrontendResourceData::classicScript(
                handle: 'vendor/example:runtime',
                package: 'vendor/example',
                source: new ViteResourceSourceData('resources/js/carousel.js', 'vendor/example'),
                loadingStrategy: PresentationLoadingStrategy::Visible,
            ),
        ],
    ));

    $widgets->registerDefinition(LayoutWidgetDefinitionData::frontendBlade(
        key: 'carousel',
        component: 'example::widgets.carousel',
        resourceGroups: ['example.carousel'],
        defaultPresentationSettings: [
            'width_mode' => 'container',
            'loading_strategy' => 'visible',
        ],
        defaultInteractionTriggers: [
            [
                'label' => 'Open gallery',
                'target_type' => 'widget',
                'behavior' => 'modal',
                'target_widget' => [
                    ['type' => 'carousel', 'data' => ['mode' => 'gallery']],
                ],
            ],
        ],
    ));
}
```

The label shows in admin diagnostics and resource selectors.

Theme metadata can still define `editor.resources` or legacy `resources`. Capell normalises those definitions through the same resolver used for package defaults. Resolution prefers theme metadata, then the loaded theme blueprint/type metadata, then registered package defaults.

The public asset manifest exposes generated resource IDs, not package keys or component names. Keep package names, model IDs, field paths, signed URLs, and editor metadata out of widget placeholders and rendered HTML.

## Interactions

Interactions are public triggers that can open lazy widgets, lazy [Layout Builder](layout-builder.md) fragments, safe URLs, or public-action fallbacks. They are designed for editor-managed video modals, form slide-overs, galleries, calculators, comparison panels, and optional content.

Every interaction has a trigger, behaviour, and target:

| Piece     | Package responsibility                                                                               |
| --------- | ---------------------------------------------------------------------------------------------------- |
| Trigger   | Provide sensible labels/icons/defaults where the widget type has an obvious action.                  |
| Behaviour | Use the shared runtime behaviours: `modal`, `slide_over`, `inline_reveal`, `replace_region`.         |
| Target    | Register widgets or integrate with Layout Builder fragments instead of adding bespoke public routes. |

Use these storage paths:

| Surface                           | Path                                                      |
| --------------------------------- | --------------------------------------------------------- |
| Widget instance                   | `data.__capell.interactions`                              |
| Widget type default               | `LayoutWidgetDefinitionData::$defaultInteractionTriggers` |
| Layout Builder block instance     | layout block `meta.interactions`                          |
| Layout Builder block type default | type `meta.interactions`                                  |

Lazy widget targets render through `/_capell/layout-widgets/{reference}`. Lazy Layout Builder fragments render through `/_fragments/{reference}`. Both use encrypted opaque references and generic failures.

Valid interaction behaviours are `modal`, `slide_over`, `inline_reveal`, and `replace_region`. Package JavaScript should not implement its own modal shell for normal widget interactions; register widget assets and let the frontend runtime fetch and mount the target.

Public triggers may include labels, style hints, generated URLs, analytics keys, and generic runtime attributes. They must not include target widget content, widget keys, component names, package names, model IDs, block keys, field paths, signed URLs, or editor metadata.

Use widget targets when the package owns a reusable experience, such as a video player or calculator. Use fragment targets when the content already exists as a public Layout Builder block and should be fetched later.

## Components

Blade components can be registered from the package provider:

```php
Blade::componentNamespace('Capell\\Example\\View\\Components', 'capell-example');
```

Livewire components should use a package prefix:

```php
Livewire::component('capell-example::preview', PreviewComponent::class);
```

When a package needs a stable component alias that other Capell code can resolve, register it with `FrontendComponentRegistry`:

```php
use Capell\Frontend\Contracts\FrontendComponentRegistryInterface;

resolve(FrontendComponentRegistryInterface::class)->register(
    key: 'capell-example.preview',
    component: 'capell-example::preview',
    aliases: ['example-preview'],
    props: ['title', 'items'],
);
```

Use the registry when content or layout state needs a stable component key. Direct Blade/Livewire registration is enough when the component is only referenced by package-owned views.

When a package replaces an existing renderer, keep the old Blade component names in `aliases` so previously saved content resolves to the new component. Content records should store only the stable key; the Blade namespace stays an implementation detail that can move between packages without a data migration.

## Routes And Reserved Paths

Register package-owned public routes from the package provider and reserve their paths so the frontend page fallback does not treat them as CMS pages.

```php
use Capell\Frontend\Support\Routing\ReservedFrontendPathRegistry;

resolve(ReservedFrontendPathRegistry::class)->reservePrefix('example-api');
resolve(ReservedFrontendPathRegistry::class)->reserveExact('example-webhook');
```

`reservePrefix('example-api')` reserves `example-api` and every path below it. `reserveExact('example-webhook')` reserves only that path. Paths are normalised, so leading/trailing slashes do not matter.

Use `FrontendRouteMiddlewareRegistry` only when the package needs to add middleware to the public page route itself. Most packages should add their own route middleware instead.

```php
use Capell\Frontend\Http\Middleware\RejectReservedFrontendPaths;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;

resolve(FrontendRouteMiddlewareRegistry::class)->insertAfter(
    RejectReservedFrontendPaths::class,
    [ExampleFrontendMiddleware::class],
);
```

The default public page middleware order starts with reserved-path rejection, then a permanent redirect for doubled and trailing slashes, `web`, maintenance, workspace context, frontend resolution, and anonymous cacheability checks. Put package middleware as late as possible so it has the resolved context it needs without bypassing reserved-path and maintenance behaviour.

Frontend registers `/_capell/layout-widgets/{reference}` for lazy widget targets and reserves `_capell`. Layout Builder registers `/_fragments/{reference}` for lazy public block fragments. Do not add plain-ID fragment routes such as `/fragments/page/12/block/hero`. Widget and fragment references must be encrypted and self-contained, and fragment/widget responses must use their own cache headers rather than the normal page HTML cache.

## Response Renderers

Use `FrontendResponseRendererRegistry` only when a package owns response rendering for a frontend runtime. The renderer receives the resolved `FrontendRenderContextData` and returns a Symfony response or Laravel `Responsable`.

```php
use Capell\Core\Enums\FrontendRuntime;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;

resolve(FrontendResponseRendererRegistry::class)->registerClass(
    FrontendRuntime::Blade,
    ExampleBladeRenderer::class,
);
```

Do not replace the default renderer for small markup changes. Use render hooks, components, or theme views first.

`capell-app/inertia` registers the renderer for `FrontendRuntime::Inertia`, the frontend middleware, and the Capell Inertia root view. Package-owned public routes that need Inertia should call `CapellInertia::render($component, $props)` so they use the shared root view and public shared props. Read [Capell Inertia runtime](../getting-started/inertia-runtime.md) before adding an Inertia renderer or adapter package.

## Cache Invalidation

### Typed public render data

Use `PublicRenderDataContributor` when a package needs hydrated data in a
cached page or static export. The contributor registry runs before the cache
key is resolved and passes only validated values to public Blade. Contributor
ordering follows the shared extension-ordering policy when that resolver is
available; package code must not depend on incidental registration order.

```php
use Capell\Frontend\Contracts\PublicRenderDataContributor;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\PublicRenderDataCacheDependencyData;
use Capell\Frontend\Data\PublicRenderDataContributionMetadataData;
use Capell\Frontend\Data\PublicRenderDataContributionData;

final class CatalogueContributor implements PublicRenderDataContributor
{
    public function key(): string
    {
        return 'example.catalogue';
    }

    public function supports(FrontendRenderContextData $context): bool
    {
        return $context->page !== null;
    }

    public function metadata(FrontendRenderContextData $context): PublicRenderDataContributionMetadataData
    {
        return new PublicRenderDataContributionMetadataData(
            fingerprint: 'catalogue-v1',
        );
    }

    public function cacheDependencyModelTypes(): array
    {
        return [Catalogue::class];
    }

    public function contribute(FrontendRenderContextData $context): PublicRenderDataContributionData
    {
        $catalogue = new CatalogueData(/* fully hydrated public fields */);

        return new PublicRenderDataContributionData(
            value: $catalogue,
            surrogateKeys: ['catalogue-' . $catalogue->id],
        );
    }
}
```

Bind the contributor and tag it with
`PublicRenderDataContributor::TAG` from the package's frontend provider. The
value must be a serialisable public DTO; models, closures, resources, signed
URLs, and authoring state fail closed. Public Blade reads
`$publicRenderData->extensionData('example.catalogue')`; it must not query or
resolve the source model. Every model named by `cacheDependencyModelTypes()`
must be an Eloquent model class, and every metadata dependency must use one of
those declared classes; invalid or mismatched declarations fail closed during
frontend bootstrap. JSON-LD and property projections should use this
same hydrated seam rather than introducing another public-data transport.

If a package model affects public output, register model-to-cache dependencies during provider boot:

```php
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Vendor\Example\Models\ExampleBanner;

public function boot(CacheInvalidationRegistry $cacheInvalidation): void
{
    $cacheInvalidation->registerDependency(
        ExampleBanner::class,
        ['example-banners', 'homepage'],
    );
}
```

Prefer exact keys. A pattern containing `*` intentionally flushes the whole `capell-frontend` cache tag because wildcard matching is not portable across cache drivers.

## Sanitising Public HTML

Do not build your own HTML allowlist. Type-hint `Capell\Core\Contracts\Security\SanitizesPublicHtml` and choose the narrowest `Capell\Core\Enums\HtmlSanitizerProfile` for the content:

| Profile            | Use it for                  | Allows                                                                                                          |
| ------------------ | --------------------------- | --------------------------------------------------------------------------------------------------------------- |
| `Strict` (default) | Short public copy           | Inline formatting, headings, lists, tables, safe links and images                                               |
| `RichText`         | Editor-authored articles    | Strict plus figures, captions, inline semantics, validated `class` tokens and heading ids                       |
| `Comment`          | Visitor-authored text       | Paragraphs, emphasis, quotes, code and lists; links get `rel="nofollow ugc noopener noreferrer"`                |
| `Embed`            | Rich text with video embeds | RichText plus sandboxed `iframe` elements for allowlisted HTTPS player paths, loaded after marketing consent    |
| `Heading`          | The big heading of a page   | `em`, `strong`, `b`, `i`, `br`, `sub`, `sup`, `small`, `mark`, and `span` with the class `accent` or `muted`    |
| `SvgUpload`        | Uploaded SVG files          | An SVG element and attribute allowlist parsed as XML; returns an empty string when the file cannot be made safe |

```php
use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Enums\HtmlSanitizerProfile;

$html = app(SanitizesPublicHtml::class)->sanitize($comment->body, HtmlSanitizerProfile::Comment);
```

No profile keeps scripts, `style` elements or attributes, event handlers, framework bindings such as `x-on:` or `wire:`, `name` attributes, or `javascript:` and `data:` URLs. Links and images are validated by the sanitiser whatever a profile allows.

A package that needs more markup extends a profile while it boots. The extension constructor refuses anything that could execute, load a resource, restyle the page or clobber page globals, so an extension can widen a profile but never bypass it. Only RichText and Embed can be extended, and Embed inherits every RichText extension; Strict and Comment carry content from many packages and from visitors, so no single package may widen them.

## Printing the Title of a Page

_Not in Capell 1.0.100: it comes with the release after it._

A page's title can carry a little formatting in the page's big heading. Where your theme or widget prints the title of a page in its `h1`, print it with `Capell\Core\Support\Content\PageHeading`:

```blade
@php
    use Capell\Core\Support\Content\PageHeading;
@endphp

<h1>{{ PageHeading::show(PageHeading::of($translation), $title) }}</h1>
```

`of()` takes the hero heading of the page where it has one of its own, otherwise its title. `ofTitle()` always takes the title. `show()` returns the formatted heading, cleaned with the `Heading` profile, or your plain words, which Blade escapes. Keep the double braces. Everywhere else, such as menus, lists, the browser tab and structured data, print the plain title. A theme that does not use the class shows the plain title in its heading too.

Give the two classes `accent` and `muted` a colour inside your headings.

Embed frames only player paths, never a whole host, so a redirect endpoint on the same host is refused. The default hosts are `www.youtube-nocookie.com/embed/` and `player.vimeo.com/video/`. The registry refuses the application, asset and storage hosts, and the sanitiser also refuses the host rendering the page and every site domain, because a frame on the page's own origin could remove its sandbox. Frames are written with `data-src` and `data-capell-consent="marketing"`, so the privacy runtime loads them once marketing consent is granted; until then it shows a translated notice in the frame's place, with a button to the choices panel when a consent manager provides one. Sanitising the output again keeps the frame. Strict output is unchanged from the sanitiser it replaced, apart from refusing link and image URLs with control characters and discarding raw-text elements.

```php
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Support\Security\HtmlSanitizerProfileExtension;
use Capell\Core\Support\Security\HtmlSanitizerProfileRegistry;

$this->app->make(HtmlSanitizerProfileRegistry::class)->extend(
    HtmlSanitizerProfile::RichText,
    new HtmlSanitizerProfileExtension(['details' => ['open'], 'summary' => []]),
);

$this->app->make(HtmlSanitizerProfileRegistry::class)->extend(
    HtmlSanitizerProfile::Embed,
    new HtmlSanitizerProfileExtension(embedHosts: ['embed.example.org' => ['/player/']]),
);
```

Use `Capell\Core\Support\Security\SvgContentSniffer::streamIsSvg()` before storing an upload: it reads the whole stream, so a long prologue cannot hide an SVG from the check.

## Layout Builder Areas

Use Layout Builder areas when a frontend package or theme needs editor-managed widgets outside the standard page body. Areas keep the normal Layout Builder storage model: widgets live in containers, and containers set `meta.area`. Missing `meta.area` values render as `main`.

An optional chrome or Layout Builder package can register `header` and render it from its theme view:

```blade
<x-capell::layout.area area="header" />
```

A package can register another area through `Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry`. A package that registers areas must require `capell-app/layout-builder` in `capell.json`:

```php
use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;

$this->app->afterResolving(
    LayoutAreaRegistry::class,
    function (LayoutAreaRegistry $registry): void {
        $registry->register(
            key: 'announcement',
            label: __('capell-example::layout_areas.announcement'),
            themeKey: 'client',
        );
    },
);
```

Use areas for header, footer, announcement, campaign, or product chrome slots that should contain normal Layout Builder widgets. Do not fake this with hidden containers in the main loop. Public area Blade must not query the database, lazy-load relationships, or emit editor markers, model IDs, field paths, package metadata, signed admin URLs, or other authoring state.

## Themes

Theme packages use `kind: "theme"` in `capell.json`. First-party child themes
declare `extends: "default"` in that manifest; it drives public view-chain
resolution when the child package and parent definition are registered and
available. `ThemeDefinitionData::$extends` remains supported metadata for local
providers and admin diagnostics, but does not select the public view chain.

Themes own presentation. Shared rendering infrastructure and the minimal `default` theme key belong in `capell-app/frontend`. Paid or client themes can override any section while inheriting the built-in default views when a section is missing.

Use a stable `themeKey` in the manifest:

```json
{
    "name": "vendor/theme-client",
    "kind": "theme",
    "themeKey": "client",
    "extends": "default",
    "requires": ["capell-app/frontend"]
}
```

At install time, Capell only accepts a theme key that belongs to an installed theme package or a theme package selected for installation. The `capell:install` option is `--theme=client`.

Themes may expose stable presentation selectors that Frontend Authoring can target later, but those selectors should already make sense as normal HTML. Avoid hidden authoring-only attributes.

## Debugging Frontend Extensions

If frontend output is missing or stale, start with [Extension Troubleshooting](extension-troubleshooting.md). The common checks are:

- `php artisan route:list` to confirm package routes are registered before the frontend fallback;
- check `ReservedFrontendPathRegistry::exactPaths()` and `prefixes()` in a focused test when package paths fall through to page rendering;
- inspect `FrontendRouteMiddlewareRegistry::all()` in a test when middleware order matters;
- assert `FrontendComponentRegistryInterface::has()` or `hasReference()` when component aliases are not resolving;
- `php artisan optimize:clear` after changing route, config, or provider registration;
- with optional HTML Cache installed, follow the [stale origin refresh procedure](../operations/troubleshooting.md#published-pages-still-show-old-content) when cached output is stale; clearing alone does not regenerate it;
- `php artisan queue:work` when invalidation or static generation is queued;
- the package asset report or `TailwindAssetsRegistry::toReport()` when CSS is missing;
- anonymous HTML inspection when cache writes are bypassed by public-output safety checks.
