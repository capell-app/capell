# Cache Invalidation

> **Who is this for?**
> Developers adding custom models that should invalidate frontend caches when changed (e.g., custom news articles, product data, or settings).

> **TL;DR:**
> Declare your custom model with Core's `CacheDependencyRegistry::declare()` to say "when this model changes, flush these cache keys." Declare it from a `runtime` provider, which every process loads, without a Frontend dependency; `CacheInvalidationRegistry::registerDependency()` still works and declares through the same Core registry. Resolve either from the container; neither is a static utility.

---

## When to use this

Cache invalidation via `CacheInvalidationRegistry` is for registering relationships between **custom models and cache keys**. Capell ships with built-in registrations for `Site`, `Language`, `Page`, `Navigation`, and `SiteDomain`, plus special-case handling for `Translation` records and site-logo `Media` (a logo change flushes the frontend tag). If you:

- Add a custom model (e.g., `BlogPost`, `TeamMember`)
- Want frontend caches to bust automatically when that model is saved/deleted
- Don't want to manually call `Cache::forget()` in observers

...then `CacheInvalidationRegistry` is your tool.

This is **not** a replacement for [fragment caching](fragment-caching.md). Fragment caching uses surrogate keys inside Blade templates; this registry uses model lifecycle events to decide which cache keys to flush. They compose: a model observer calls the registry to flush keys, then flushes fragments tagged with surrogate keys (if any).

## How It's Wired

The registry is a container-managed service. Register dependencies during service-provider boot, then call `invalidateForModel()` from observers or listeners that handle model changes. Observers in `packages/core/src/Observers/` (e.g., `SiteObserver`, `PageObserver`, `LanguageObserver`) trigger events (`PageSaved`, `PageDeleted`) that are consumed by listeners in `packages/frontend/src/Listeners/`.

**Current flow (built-in models):**

1. Model observer (e.g., `PageObserver::saved()`) calls `CapellCoreHelper::flushCache()` with enum-based keys, **or** fires an event like `PageSaved`
2. Frontend listeners like `PurgeCdnCacheOnPageChangeListener` handle the event and call custom logic (e.g., `PurgeCdnCacheByPageAction`)
3. For custom models, wire the observer to call `resolve(CacheInvalidationRegistry::class)->invalidateForModel(ModelClass::class)`

**File locations:**

- Registry: `packages/frontend/src/Support/Cache/CacheInvalidationRegistry.php`
- Package declarations: `packages/core/src/Support/Cache/CacheDependencyRegistry.php`
- Built-in registrations: `packages/frontend/src/Support/Cache/CacheInvalidationDependencyRegistry.php` (`BUILT_IN_DEPENDENCIES`)

## Public API

| Method               | Signature                                                                    | Purpose                                                                                                                                                       |
| -------------------- | ---------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `registerDependency` | `registerDependency(string $modelClass, string\|array $cachePatterns): void` | Register one or more cache patterns for a model class. Patterns are merged with any existing registrations for that class. Pass a string or array of strings. |
| `invalidateForModel` | `invalidateForModel(string $modelClass): void`                               | Look up patterns for a model class and flush the appropriate cache keys. Called from model observers.                                                         |

## What "patterns" means

Patterns are cache **keys or tags**, passed to Laravel's cache driver:

- **Exact-key patterns** (no `*` wildcard): forwarded to `Cache::forget($pattern)`, matching exact cache keys
    - Example: `'sites'`, `'languages'`, `'page-error-404'`

- **Wildcard patterns** (contain `*`): invalidate every key matching the pattern
    - Example: `'page-*'`, `'site-related-*'`
    - The registry turns the pattern into an `invalidatePattern` rule, and `CapellCacheManager::invalidateCachePattern()` bumps a per-pattern generation so matching keys miss on their next read; unrelated keys are kept
    - Only the fallback (a Site root, or a failed dependency traversal) flushes the whole `capell-frontend` tag

## Example — registering a custom model

Create a custom model observer for your `BlogPost` model:

```php
<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\BlogPost;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;

final class BlogPostObserver
{
    public function saved(BlogPost $blogPost): void
    {
        resolve(CacheInvalidationRegistry::class)->invalidateForModel(BlogPost::class);
    }

    public function deleted(BlogPost $blogPost): void
    {
        resolve(CacheInvalidationRegistry::class)->invalidateForModel(BlogPost::class);
    }
}
```

Register the dependency in your app's service provider:

```php
<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\BlogPost;
use Capell\Core\Support\Cache\CacheDependencyRegistry;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(CacheDependencyRegistry $cacheDependencies): void
    {
        $cacheDependencies->declare(
            modelClass: BlogPost::class,
            cachePatterns: ['blog-posts', 'blog-posts:*', 'homepage-featured'],
        );
    }
}
```

Now, when a `BlogPost` is saved or deleted, the observer calls `invalidateForModel()`, which flushes `'blog-posts'` and `'homepage-featured'` keys exactly, and (because `'blog-posts:*'` contains `*`) invalidates every key matching `blog-posts:*`.

## Companion APIs

**Fragment caching vs. invalidation registry:**

- **`FragmentCache::invalidateBySurrogateKey(string $surrogateKey)`** — Invalidates fragments tagged (through the third `@cache` argument) with this surrogate key. Call it on the resolved service from event listeners or observers when you want surgical invalidation of specific fragments.
    - Example: `@cache('featured-posts', 3600, ['featured-posts:list'])`; later, `FragmentCache::invalidateBySurrogateKey('featured-posts:list')` clears just that fragment.

- **`CacheInvalidationRegistry::registerDependency()` + `invalidateForModel()`** — Used for **model-driven invalidation**. Declares "when MODEL X changes, flush THESE cache keys." Typically called from model observers, not directly in templates.

The registry is **declaration-time** (in service providers); fragment invalidation is **event-time** (in observers/listeners). Use both:

```php
// Service provider: declare the registry
$registry = resolve(CacheInvalidationRegistry::class);

$registry->registerDependency(
    BlogPost::class,
    ['blog-posts', 'blog-featured-*'],
);

// Observer: invalidate both registry keys and fragment surrogates
public function saved(BlogPost $blogPost): void {
    resolve(CacheInvalidationRegistry::class)->invalidateForModel(BlogPost::class);
    resolve(FragmentCache::class)->invalidateBySurrogateKey('blog-featured');
}
```

## Gotchas

- **Register in `boot()`, not `register()`** — service providers should register dependencies in `boot()` rather than `register()`, ensuring other packages have already initialized. Many CMS extensions register their own cache patterns and depend on a predictable boot order.

- **Declare wildcard patterns in every process** — the key of a stored value counts the wildcard patterns its process knows. A server with the `public` runtime role loads no `admin` provider, so a pattern declared only there makes a save clear another key than the one visitors read. Declare it from a `runtime` provider, and never pass `invalidateCachePattern()` a pattern you have not declared.

- **Model class must be fully qualified** — pass the full namespace: `BlogPost::class` or `'App\Models\BlogPost'`, not just `'BlogPost'`.

- **Multiple registrations merge** — calling `registerDependency()` twice for the same model class merges the pattern arrays:

    ```php
    $registry = resolve(CacheInvalidationRegistry::class);

    $registry->registerDependency(Post::class, ['posts']);
    $registry->registerDependency(Post::class, ['featured']);  // Now Post maps to ['posts', 'featured']
    ```

- **Wildcards invalidate by pattern** — a pattern containing `*` invalidates every key that matches it, not the whole tag. Keep patterns narrow so unrelated keys stay warm.

- **Observer must be wired** — the registry only works if your model observer is registered. Register it in a service provider:

    ```php
    BlogPost::observe(BlogPostObserver::class);
    ```

- **No automatic wiring** — unlike Capell's built-in models (registered in core observers), custom models are **not** automatically observed. You must wire the observer yourself.

## Graph-based dependent-page invalidation

![A Layout or Media change producing graph-derived dependent-page rules that are combined with broader registered rules](../images/capell-cache-invalidation-impact.svg)

Which pages are reached through recorded dependencies? A Page with no recorded dependency path is outside the **graph-derived subset**, not necessarily outside the final invalidation plan. [CacheInvalidationRegistry](../../packages/frontend/src/Support/Cache/CacheInvalidationRegistry.php) also merges registered class rules, and site-logo Media uses a broader Site/Page rule path. The declared plan does not promise automatic rebuilds of external consumers, search indexes or CDNs. This is a source-level explanation, not a cache execution test.

[Canonical Mermaid source](../images/capell-cache-invalidation-impact.mmd)

Pattern registration answers "which cache keys does this model flush." A second, finer path answers "which **pages** must re-render because this model changed": content-graph edges. Extractors (`ContentGraphExtractor` implementations in `packages/core`) record edges such as `Page —UsesLayout→ Layout` or `Page —FoundOnPage→ Page`; when a model changes, `CacheInvalidationRegistry` walks the stored edges from target to source (`dependentPages()`) and plans page-level invalidation for every dependent page it reaches.

Core registers `FoundOnPage` edges for pages embedded in another page's composed block content — widget page references and curated listings. The shipped `PageEmbedContentGraphExtractor` walks every translation's block content and treats these data keys as embedded page references:

| Key           | Shape        | Notes                                                                 |
| ------------- | ------------ | --------------------------------------------------------------------- |
| `page_id`     | single key   | `PageSelect` state in widget and section data                         |
| `pageable_id` | single key   | Skipped when a sibling `pageable_type` resolves to a non-`Page` model |
| `page_ids`    | list of keys | Curated listings                                                      |
| `pages`       | list of keys | Curated listings                                                      |

The `__capell` envelope is system state and is never scanned. Self-references and non-numeric values are ignored, traversal is bounded (depth 64, 10,000 nodes), and the edges register with `Weak` strength so embeds inform invalidation and impact previews without blocking deletes.

Core also registers `ReferencedByProperty` edges from a page or term to every media item, page and term its structured property values point at (`media_id`, `referenced_page_id`, and `term_id` or `referenced_term_id`). An edge is `Strong` when the property must be filled before the page can publish, so deleting that target is blocked; any other property reference is `Weak` and deleting it shows a warning. The edges are refreshed whenever a property value is saved or deleted. Permanently deleting a media item clears the property values that pointed at it, and the database foreign key does the same for direct deletes; a trashed media item stays referenced so restoring it brings the values back.

If your widget stores embedded pages under different keys, register your own extractor — tag it with `ContentGraphRegistry::TAG` or declare a `content-graph` manifest contribution — and emit `FoundOnPage` edges with the embedding page as the **source** and the embedded page as the **target**. The dependent-page walk follows edges from target to source, so that direction is what makes an embedded-page edit reach the embedding page. See the [extension point API reference](../packages/extension-point-api-reference.md).

## Related guides

- [Fragment caching](fragment-caching.md) — cache expensive Blade partials with surrogate key invalidation.
- [ETag and conditional responses](etag-and-conditional-responses.md) — validate client caches without recomputing.
- [Critical asset optimisation](critical-asset-optimization.md) — defer non-critical CSS and JS for faster first paint.
- [Performance index](README.md)
