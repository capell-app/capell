# Frontend Resources

Capell uses one typed resource graph for application Vite entries, package-published files, trusted CDN resources, inline trusted code, loading strategies, hints, dependency ordering, diagnostics, and optimisation. Use this graph for CSS and JavaScript; render hooks are for public markup.

![Frontend resources flow from typed declarations through planning and activation to safe public output.](images/frontend-resource-pipeline.svg)

## Application Vite entries and dependencies

Register npm requirements with `FrontendPackageDependencyRegistry`:

```php
$registry->register(new FrontendPackageDependencyData(
    name: 'swiper',
    versionConstraint: '^12.0',
    type: FrontendPackageDependencyType::Runtime,
    package: 'acme/gallery',
));
```

Contribute the application entry with `new ViteResourceSourceData('resources/js/gallery.js')`. Run `php artisan capell:frontend-after-install` to print the deterministic dependency, Vite-input, publication, and build plan. Non-interactive execution mutates only with `--apply`.

Applications must include the generated entries:

```js
import { capellViteInputs } from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js'

laravel({
    input: [
        'resources/css/app.css',
        'resources/js/app.js',
        ...capellViteInputs(),
    ],
})
```

Doctor reports missing integration when generated entries exist.

### Vite plugins from packages

A package whose entry points need a Vite plugin, such as `.vue` files and `@vitejs/plugin-vue`, registers the plugin's npm package name with `FrontendVitePluginRegistry` and declares the package itself through `FrontendPackageDependencyRegistry`:

```php
$this->callAfterResolving(
    FrontendVitePluginRegistry::class,
    static fn (FrontendVitePluginRegistry $registry) => $registry->register(
        '@vitejs/plugin-vue',
        'capell-app/inertia-vue-adapter',
        ['template' => ['transformAssetUrls' => ['base' => null, 'includeAbsolute' => false]]],
    ),
);
```

The build loads every registered plugin through `capellVitePlugins()`. It resolves each package from the application's own `node_modules`, including ESM-only packages, and calls its default export with the registered JSON options. Each plugin is called once, so two packages that register the same plugin must use the same options. Capell adds the helper when it integrates the Vite configuration. An application integrated earlier gets it the next time `capell:frontend-after-install --apply` runs while a package needs a plugin:

```js
import {
    capellViteInputs,
    capellVitePlugins,
} from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js'

export default defineConfig({
    plugins: [capellVitePlugins(), laravel({ input: [...capellViteInputs()] })],
})
```

Capell changes the plugins only when a package needs one. It edits only the exported configuration's own `plugins` array, and ignores comments, strings and nested arrays such as PostCSS or Rollup plugins. It stops before writing anything, with a message asking you to add `capellVitePlugins()` yourself, in these cases:

- the configuration is a function;
- it has no top-level `plugins` array;
- it imports the helper differently.

## Published package resources and conditional widgets

Published files remain outside Vite. Register a typed group for LayoutBuilder selection:

```php
$resources->register(new FrontendResourceGroupData(
    key: 'acme.gallery',
    label: 'Gallery',
    package: 'acme/gallery',
    resources: [
        FrontendResourceData::style(
            handle: 'acme/gallery:style',
            package: 'acme/gallery',
            source: new PublicResourceSourceData('/vendor/acme-gallery/gallery.css'),
            loadingStrategy: PresentationLoadingStrategy::Visible,
        ),
        FrontendResourceData::classicScript(
            handle: 'acme/gallery:runtime',
            package: 'acme/gallery',
            source: new PublicResourceSourceData('/vendor/acme-gallery/gallery.js'),
            loadingStrategy: PresentationLoadingStrategy::Visible,
        ),
    ],
));
```

LayoutBuilder is the selection-to-activation bridge. Visible, idle, and interaction targets remain independent; shared canonical resources load on the first valid trigger and are deduplicated.

## Trusted CDN resources

The simple CDN case is concise:

```php
FrontendResourceData::classicScript(
    handle: 'acme/maps:leaflet',
    package: 'acme/maps',
    source: new ExternalResourceSourceData('https://cdn.example.com/leaflet@1.9.4.js'),
);
```

Add security metadata when available:

```php
new ExternalResourceSourceData(
    httpsUrl: 'https://cdn.example.com/library@2.1.0.js',
    integrity: 'sha384-BASE64_DIGEST',
    crossOrigin: CrossOrigin::Anonymous,
    referrerPolicy: ReferrerPolicy::NoReferrer,
);
```

External URLs must be absolute HTTPS without credentials or fragments; query strings are preserved. `capell-frontend.external_resources.integrity_policy` is `warn` by default and `require` rejects missing SRI.

Declare dependent libraries by stable handle:

```php
$plugin = FrontendResourceData::classicScript(
    handle: 'acme/charts:labels',
    package: 'acme/charts',
    source: new ExternalResourceSourceData('https://cdn.example.com/labels@2.js'),
    dependsOn: ['acme/charts:library'],
);
```

Async scripts cannot declare or satisfy ordered dependencies.

## Hints, CSP, and trust

Trusted PHP may use `inlineStyle()` and `inlineScript()`; the renderer applies Laravel Vite's nonce. Use typed `FrontendResourceHintData` for preload, module-preload, preconnect, and DNS-prefetch. Capell does not automatically preconnect to external origins.

Plans report required `script-src`, `style-src`, `connect-src`, and `font-src` origins but do not change CSP headers. The application owns CSP authorisation and nonce propagation.

Editor-controlled theme data may select trusted registered groups or local public paths. It cannot introduce remote URLs or inline executable code.

## Diagnostics and tests

Doctor and page-resource diagnostics report source validity, missing dependencies, cycles, aliases, package ownership, activation reasons, placement, SRI, CSP origins, local raw/gzip sizes, and remote resources as unmeasurable. Public requests never fetch third-party assets for measurement.

Tests should prove presence and absence, dependency order, placement, canonical deduplication, lazy activation, and that anonymous HTML/events contain only URLs, attributes, and opaque resource tokens—not Composer packages, internal handles, model IDs, selectors, field paths, permissions, or signed URLs.

## Stylesheet recovery

Critical-CSS-eligible stylesheets are rendered with Capell's stable recovery runtime. If the intended full stylesheet fails, the runtime loads the configured stable fallback, marks the document as `data-frontend-styles="fallback"`, and retries the intended URL with bounded cache-busting delays. A successful retry activates the full stylesheet, removes the fallback, marks the document as loaded, and dispatches `capell:stylesheet-recovered`. When more than one eligible stylesheet is present, the fallback remains active until every failed stylesheet has recovered.

The package default fallback is `/vendor/capell-frontend/capell-frontend.css`. It keeps a failed page readable, but an application with a branded frontend bundle should configure `capell-frontend.stylesheet_recovery.fallback_url` to a stable, atomically published full bundle. The runtime is inlined in the head by default, so the page makes no blocking request for it and the cached or exported HTML carries no per-response nonce. When your policy enforces `script-src`, add the content hash returned by `StylesheetRecoveryRenderer::cspHashSource()`; the hash changes only when the package runtime changes, so rebuild public HTML caches after upgrading. Set `capell-frontend.stylesheet_recovery.inline` to `false` (`CAPELL_FRONTEND_STYLESHEET_RECOVERY_INLINE`) to keep the external script, which is also served from `/vendor/capell-frontend/stylesheet-recovery.js`; keep package assets in the normal `laravel-assets` publication step.

Recovery is the last safety net, not the release strategy. Content-hashed assets referenced by cacheable HTML must remain available for at least the complete HTML cache and stale-serving window. See [Server Configuration](server-config.md#release-safe-vite-assets).

## Breaking upgrade

Mix, loose `css()`/`js()` builders, `FrontendAssetRequirementData`, `FrontendAssetManifestData`, `FrontendAssetContributor`, `FrontendAssetManifestRenderer`, `VendorAssetData::buildAsset()`, and `VendorAssetData::npmDependency()` were removed. Use typed source/factory declarations, `FrontendResourceContributor`, `FrontendResourcePlanRenderer`, and `FrontendPackageDependencyRegistry`.

## Browser baseline

Public runtimes must parse and run on Safari and iOS Safari 16, Chrome and Edge 110 and Firefox 115. Vite lowers bundled syntax to that target, but it adds no missing built-ins, and scripts PHP inlines as written are not lowered at all. Read the [frontend browser baseline](../../../docs/standards/frontend-browser-baseline.md) before adding or changing a runtime; `tests/JavaScript/browser-baseline.test.mjs` enforces it.

## Verify published package assets

The package build workflows use `npm ci` and compare every rebuilt file under
`publishes/build` with the checked-in output, including added and removed files.
From `packages/frontend`, run:

```bash
npm ci --no-audit --no-fund
node ../../scripts/check-package-build.mjs .
node --experimental-vm-modules --test tests/JavaScript/published-widget-runtime.test.mjs
```

A drift failure leaves the rebuilt assets available for review and commit.
Regenerate with the package's pinned dependencies; do not hand-edit minified
bundles. The same build check runs for `packages/admin`. The runtime regression
compares source and published behaviour so a stale bundle cannot silently retain
an older deferred-fragment implementation.
