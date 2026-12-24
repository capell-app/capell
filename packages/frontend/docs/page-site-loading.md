# Frontend Page And Site Loading

Capell frontend requests resolve site, language, page, layout, and theme state before the public renderer runs.

Use this when changing `capell-app/frontend` routing, cache behaviour, runtime selection, or request-scoped frontend state.

## High-level flow

- A request enters the app and the Frontend middleware invokes the Frontend Kernel.
- The Kernel builds a FrontendWork with the HTTP request and a FrontendState (scoped per request).
- The Kernel runs a sequence of steps (a Laravel Pipeline) to resolve site/domain/language, page, layout, theme, and build a renderable context.
- The result is a `FrontendBootstrapResult` that may contain:
    - `redirect`: an early redirect, such as a default-site redirect.
    - `error`: HTTP error details, such as a 404 for bots.
    - `context`: the resolved `FrontendContext` used by rendering.

## Container bindings (service provider)

`FrontendServiceProvider` registers the key interfaces used by the pipeline:

- `UrlSignatureVerifierInterface` maps to `FrontendUrlSignatureService`.
- `AssetsRegistryInterface` maps to `FrontendAssetsService`.
- `FrontendSettingsReaderInterface` maps to `FrontendSettingsReader`.
- `SettingsMigrationProviderInterface` maps to `FrontendSettingsMigrationProvider`.
- `FontMimeTypeResolverInterface` maps to `FontMimeTypeResolver`.
- `FrontendResponseRendererRegistry` is scoped and registers Blade and Livewire response renderers.
- `RenderedModelTracker` is scoped and defaults to `CapturingRenderedModelTracker`.
  Loaders that serve a model from cache track it, because a cache hit fires no
  `retrieved` event. A tracker that also implements
  `CapturesRenderedModelIdentities` lets `PublicPageRenderDataCache` store the
  model types and keys a render tracked beside the cached render data and
  declare them again on every hit. These identities are internal cache
  metadata and never reach public output.

Scoped state:

- `FrontendState` is scoped per request.
- `FrontendContextReader` resolves to `FrontendState`.
- The `Frontend` facade resolves `FrontendContextReader`; it is a Laravel facade over the scoped reader, not a separate frontend-context wrapper.
- `FrontendKernelInterface` is scoped and receives the scoped `FrontendState`.

Kernel registration:

- `FrontendKernelInterface` is bound to `FrontendKernel` with the steps from `config('frontend.kernel.steps')`.
- The default steps are:
    1. `SiteResolveStep`
    2. `ApplyLocaleStep`
    3. `SetUrlGeneratorStep`
    4. `PageResolveStep`
    5. `LayoutResolverStep`
    6. `ThemeResolverStep`
    7. `RegisterThemeViewsStep`
    8. `NotifySubscribersStep`

Aux services:

- `ThemeViewRegistrar` is a singleton. It implements Core's Octane reset contract so a theme registered for one request cannot remain in the `capell::` view namespace for the next long-running worker request.
- `FrontendCachePolicy` is a singleton.
- `LayoutWidgetRegistry` from `capell/core` provides frontend Blade and Livewire component aliases.
- `OnFrontendContextResolved` is a singleton listener.
- The URL generator binding switches to `SiteUrlGenerator` when `capell-frontend.use_site_domain_for_urls` is true. Otherwise it uses Laravel's `UrlGenerator`.

## Stored page data and changed records

`PublicPageRenderDataCache` stores the data a page is rendered from (`capell-frontend.public_render_data_cache`, on by default). A stored entry is used only while every record the page shows is as it was when its request opened.

- Core notes every Eloquent model loaded during the request, whatever its class.
- When a model that a page can show is updated, deleted or restored, Core records the change once the transaction commits. The cost is the same however many pages show the record.
- A page can show a model registered with `CapellCore::registerModels()`, or one that implements `Publishable` or `Statusable`. Saving any other model costs nothing, and a page showing it is right again when its saved data expires (`capell.cache_ttl`, 60 seconds by default).
- Nothing is written for a table until a page has shown a record from it. The first page to do so is not stored on that visit; the next visit stores it.
- The next visit to a page that shows it builds the page again. Other pages stay stored. One visitor builds while the others wait.
- An entry stops being used when a record on the page reaches its `visible_from` or `visible_until`.
- When a record comes back into public view (restored, or given new publication dates), every page is built again on its next visit, because a page stored while it was hidden may not name it. The same applies to a changed `status` on a `Statusable` model.
- A draft row (`workspace_id` above 0) does not make live pages build again.

What a package has to do:

- **Register its models** with `CapellCore::registerModels()`. Stored HTML is cleared only for registered models. Without this, a visitor can keep getting the stored page after the record is edited or deleted, even though the saved page data is right.
- **Track records served from its own cache.** Call `track()` on `RenderedModelTracker` for each one, because a cached model fires no `retrieved` event.
- **Load what it shows as models.** Records read with `pluck()`, `toBase()` or inside `withoutEvents()` are not noted, so a change to one is not seen. Track those too.
- **Report changes that fire no model event**, such as a query update or `saveQuietly()`. Call `CacheInvalidationRegistry::invalidateChangedModel()` with the changed model after the commit.
- **Report a date that has passed.** Saving a record with nothing changed does not report one. Pass the unchanged `Publishable` record to the same method from a scheduled command. Core then dispatches `FrontendSurrogateKeysInvalidated`, so a package that stores HTML can withdraw the pages showing it. A model on Core's own schedule (`SchedulesPublication`) needs nothing more.

A package that stores HTML should also listen for `FrontendSurrogateKeysInvalidated`: Core dispatches it with the `site-{id}` key when a `Publishable` record is restored.

## Runtime manifest contributors

`ResolveFrontendRuntimeAction` owns the generic Blade, Livewire, and Inertia runtime decision. Optional packages that need extra public frontend runtime flags should not be referenced directly from `capell/frontend`; they should implement `Capell\Frontend\Contracts\FrontendRuntimeManifestContributor` and tag the implementation with `FrontendRuntimeManifestContributor::TAG`.

Contributors receive the resolved `FrontendContextReader` and mutable `FrontendRuntimeManifestData`, letting add-ons contribute runtime flags while frontend remains safe to install on its own.

A package that knows a page will hold a Livewire component should still say so here, so the theme can load the runtime where it wants it. When nobody did, `CompleteLivewireRuntimeAction` looks at the finished HTML and adds Livewire's styles and script to a page that holds a component without them. It runs before the response leaves the renderer, so a stored copy is as complete as the first visitor's page. Livewire's own automatic injection is too late for that: it runs after the middleware that stores the page.

## Pipeline steps (summary)

- `SiteResolveStep`: resolves the site, language, domain, and canonical page-relative path from the full URL. It assigns that path to both `FrontendState::effectiveUrl()` and `FrontendState::relativePath()` and may redirect to the default site when enabled.
- `SetUrlGeneratorStep`: applies the frontend URL generator state for the resolved request, then restores Laravel's previous forced root and scheme when the step finishes or throws.
- `PageResolveStep`: resolves the target page, supports wildcard routes, error page fallback, and returns a plain 404 to crawlers when no page is found. That applies only to Capell's own page route: an address another route answers, such as `llms.txt` or a feed, is served whoever asks.
- `LayoutResolverStep`: chooses the layout for the resolved page.
- `ThemeResolverStep`: chooses the theme for rendering.
- `RegisterThemeViewsStep`: registers theme view paths for Blade.
- `NotifySubscribersStep`: emits `FrontendContextResolved` with an immutable snapshot of the scoped state.

## Error and redirect handling

- Redirects short-circuit the pipeline and return immediately from the Kernel.
- Errors also short-circuit; on Capell's page route crawlers receive an immediate plain 404 when the page cannot be resolved. It is never stored, so the next person still gets the site's own not-found page.

## Config toggles

- `capell-frontend.redirect_default_site`: When true, unresolved domains redirect to the default enabled SiteDomain.
- `capell-frontend.use_site_domain_for_urls`: Switches URL generation to include site domain rules.
- `capell-frontend.debug_log`: Adds extra debug logging in resolution steps.
- `frontend.kernel.steps`: Overrides the pipeline step list when an application needs a custom frontend bootstrap sequence.

`ParseUrlStep` and `NormalizeDomainPathStep` remain available as deprecated no-op compatibility steps throughout 1.x. Custom pipelines should remove them; both classes will be removed in 2.0.

## Caching

- `FrontendCachePolicy`, `PageModelCache`, `PublicPageRenderDataCache`, `PageListingCache`, and `PageHydrator` manage frontend cache behaviour.
- Read the [Frontend guide](../../../docs/frontend/guide.md) for HTML caching details.

## Long-running worker safety

Frontend keeps request-specific rendering state out of public singletons wherever possible. When a singleton is unavoidable, it must implement `Capell\Core\Octane\Resettable` and be tagged with `Resettable::TAG` so Core can flush it after an Octane operation.

The built-in resettable frontend service is:

- `ThemeViewRegistrar`, which restores the default `capell::` Blade namespace.

Cache invalidation dependency declarations live in a boot-lifetime singleton so package registrations survive between Octane operations. The execution registry and its request-aware collaborators are scoped and replaced automatically for each operation; neither lifetime is reset-tagged. Fragment cache directive compilation is also scoped and is not reset-tagged.

Do not store the current site, page, language, theme, preview context, signed URL, or admin/editor state in an untagged singleton. Use scoped bindings for request state and use resettable singletons only for services that genuinely need to survive container boot.

## Testing coverage

Unit and integration tests validate the pipeline contracts:

- Integration: FrontendKernelTest boots the kernel end-to-end.
- Unit and integration coverage includes kernel steps, rendering strategy behaviour, site/page loader behaviour, cache helpers, and public rendering contracts.
