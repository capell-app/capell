# Package Anatomy

A typical local package lives in the consuming app's configured package path, such as `packages/<name>`.

For a new package, start with the scaffold command:

```bash
php artisan capell:make:extension vendor/example --profile=minimal --path=packages
php artisan capell:make:extension vendor/example-tools --profile=full --path=packages
```

```text
packages/example
├── README.md
├── capell.json
├── composer.json
├── config
├── database
│   ├── factories
│   ├── migrations
│   └── settings
├── docs
├── resources
│   ├── lang/en
│   └── views
├── routes
├── src
│   ├── Actions
│   ├── Data
│   ├── Filament
│   ├── Models
│   ├── Providers
│   └── Support
└── tests
```

Only create folders the package actually needs.

## Composer Metadata

Use a narrow package name and PSR-4 namespace:

```json
{
    "name": "capell-app/example",
    "type": "library",
    "autoload": {
        "psr-4": {
            "Capell\\Example\\": "src",
            "Capell\\Example\\Database\\Factories\\": "database/factories"
        }
    },
    "extra": {
        "laravel": {
            "providers": ["Capell\\Example\\Providers\\ExampleServiceProvider"]
        }
    }
}
```

Composer autoloading makes package classes available. `capell.json` tells Capell how the package is discovered, installed, and activated.

Keep `extra.laravel.providers` to the package bootstrap provider only, and never repeat that class in a `capell.json` bucket. Composer discovery boots a provider unconditionally while the manifest buckets are gated on the extension being enabled, so a class named in both loads even when the package is disabled. The exception is the [public role](../operations/runtime-roles.md), which leaves out a provider that `capell.json` lists only under `admin` or `install`. Additional, gated providers — the metadata, install, admin, and frontend providers in the example below — belong in the manifest map and nowhere else.

## Capell Manifest

`capell.json` uses manifest v3 metadata plus lifecycle and provider routing. The [Manifest reference](manifest-reference.md) lists every top-level key. Older manifest fields such as `capell-version` are rejected by the manifest validator; manifest v3 uses `capellApiVersion`.

```json
{
    "manifest-version": 3,
    "name": "capell-app/example",
    "slug": "example",
    "displayName": "Example",
    "kind": "package",
    "visibility": "catalogue",
    "capellApiVersion": "^1.0",
    "version": "1.0.0",
    "description": "Example extension for Capell.",
    "product": {
        "group": "Capell Operations",
        "tier": "premium"
    },
    "namespace": "Capell\\Example\\",
    "surfaces": ["admin", "frontend", "console"],
    "dependencies": {
        "requires": ["capell-app/core", "capell-app/admin"],
        "supports": [],
        "conflicts": []
    },
    "providers": {
        "metadata": ["Capell\\Example\\Providers\\MetadataServiceProvider"],
        "install": ["Capell\\Example\\Providers\\InstallServiceProvider"],
        "runtime": ["Capell\\Example\\Providers\\RuntimeServiceProvider"],
        "admin": ["Capell\\Example\\Providers\\AdminServiceProvider"],
        "frontend": ["Capell\\Example\\Providers\\FrontendServiceProvider"]
    },
    "contributes": [],
    "contributionTraceability": {},
    "database": {
        "migrations": true,
        "settings": false,
        "requiredTables": []
    },
    "actions": {
        "install": "Capell\\Example\\Actions\\InstallExampleAction",
        "setup": null,
        "uninstall": null,
        "afterInstall": null
    },
    "commands": {
        "install": "capell:example-install",
        "afterInstall": null,
        "afterInstallParams": [],
        "setup": null,
        "setupParams": [],
        "upgrade": null,
        "demo": null,
        "demoParams": [],
        "faker": null,
        "fakerParams": []
    },
    "settings": [],
    "permissions": [],
    "capabilities": [],
    "performance": {
        "frontendRenderBudgetMs": 50,
        "adminQueryBudget": 25,
        "cacheTags": [],
        "cacheSafety": {
            "cacheable": false,
            "sensitiveOutput": false,
            "queueInvalidation": false,
            "variesBy": [],
            "invalidationSources": []
        }
    },
    "healthChecks": [],
    "commercial": {
        "proposedLicense": "paid",
        "requestedCertification": "community",
        "supportPolicy": "community",
        "privateDocsRequested": false
    },
    "marketplace": {
        "summary": "Adds an example Capell extension.",
        "categories": ["example"],
        "screenshots": []
    }
}
```

Use `dependencies.requires` for packages that must be installed before this package can work. Keep it honest: a package that registers an admin page, an Extensions page action, a Filament resource, or admin translations must require `capell-app/admin`. Use `dependencies.supports` for support packages that should be pulled into an install only when their own requirements are already selected or installed. Support packages that should not appear as standalone product choices should set `"visibility": "support"`; the installer can still add them through `dependencies.supports`.

The command map is lifecycle metadata. Capell reads install, after-install, setup, upgrade, demo, and faker command keys where those workflows apply. It also reads `commands.doctor`: `capell:doctor` runs each installed package's declared doctor command as part of its report. Package _health checks_ are separate, and come from the top-level `healthChecks` manifest list rather than the command map.

Composer presence makes a package available. `capell_extensions.status = enabled` makes it active. Optional packages must not register runtime providers unless enabled.

`providers` is Capell's lifecycle-aware provider map. It is separate from Composer's `extra.laravel.providers`: Composer discovery makes classes available, while this map lets Capell register safe install providers separately from active runtime providers.

Provider keys:

- `metadata`: may load for discovered packages and must not change runtime behaviour.
- `install`: may load for console/installer workflows before the package is enabled.
- `runtime`: loaded only when the package is enabled.
- `admin`: loaded only when the package is enabled. Use it to group admin providers.
- `frontend`: loaded only when the package is enabled. Use it to group frontend providers.

`runtime`, `admin`, `frontend`, and `auth` are resolved together behind a single enabled check — the bucket names document intent and keep registration organised, but they do **not** filter by request context. An `admin` provider still loads on frontend requests once the package is enabled, so guard admin-only work inside the provider rather than relying on the bucket.

Use `surfaces` to declare the runtimes a package participates in, then use `providers` to route concrete service provider classes for those runtimes. This keeps install-only wiring out of normal HTTP requests and documents which provider owns which responsibility. It does not gate by request context — see the note above — so guard admin-only work inside the provider rather than relying on the bucket name.

Use `product.group` and `product.tier` to keep the installer, Marketplace, and docs aligned with the package grouping. See [Package product groups](product-groups.md).

The manifest above shows both lifecycle blocks so you can recognise them, but a new package should declare **only `actions`**. `actions` holds class-strings implementing `PackageLifecycleAction`; `commands` holds legacy artisan command names and is refused by web-triggered installs, so a `commands`-only package cannot be installed from the admin Marketplace. The Foundation packages still ship `commands` because they predate the Action contract. See [Lifecycle: actions and commands](build-extension-end-to-end.md#lifecycle-actions-and-commands).

### Manifest values and cache safety

The manifest schema and validator accept a closed list of values for the product and commercial fields. `capell:extension-audit`, local loading and Marketplace submission all use the same validator.

| Field                               | Allowed values                                                                 |
| ----------------------------------- | ------------------------------------------------------------------------------ |
| `product.tier`                      | `free`, `premium`, `core`                                                      |
| `commercial.proposedLicense`        | `free`, `paid`, `included`, `private`                                          |
| `commercial.requestedCertification` | `uncertified`, `community`, `partner`, `first-party`                           |
| `commercial.supportPolicy`          | `community`, `standard`, `priority`, `capell-first-party`, `project`, `author` |

These commercial fields are proposals; Marketplace review decides the certification and licence a listing actually gets. A third-party package chooses the closest listed product group.

`performance.cacheSafety.cacheable` is `true` when your output is stored in Capell's public page cache. A cacheable surface must list at least one invalidation source, each one of:

- `{ "model": "<ModelClass>", "events": ["created", "updated"] }` for a model whose changes alter the output.
- `{ "settings": "<SettingsClass>" }` for output driven by a settings class. Saving it refreshes the stored public pages of every site.
- `{ "event": "<EventClass>" }` for output that changes when an event fires.

`capell.json` may start with `"$schema": "https://capell.app/schema/capell-manifest-v3.schema.json"` so editors can offer completion. Capell ignores the key.

Declare the Capell API range your package supports with `capellApiVersion` — see [Extension API versioning](extension-api-versioning.md).

### Capability contracts between optional packages

Never reach another optional package by class name (`class_exists('Capell\\FormBuilder\\…')`, `implode('\\', ['Capell', …])`). Core owns a typed seam for each cross-package capability in `Capell\Core\Enums\CapabilityContract`, and a package declares the ones it provides and consumes with the major version it implements:

```json
"capabilityContracts": {
    "provides": { "form-submissions": 1, "form-catalogue": 1 },
    "consumes": { "campaign-conversions": 1 }
}
```

The manifest validator rejects unknown keys, class names and versions Core does not define.

| Capability                  | Provider does                                                                                                              | Consumer uses                                                                                                                                                                                                                    |
| --------------------------- | -------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `form-catalogue`            | `CapabilityRegistry::provide(FormCatalogue::class, YourCatalogue::class)` while booting; the registry is frozen after boot | Type-hint `Capell\Core\Contracts\Capabilities\FormCatalogue`; it resolves to `NullFormCatalogue` when nothing provides it, or when the provider fails, which is reported                                                         |
| `layout-widget-host`        | `CapabilityRegistry::provide(LayoutWidgetHost::class, YourHost::class)` while booting                                      | Type-hint `Capell\Core\Contracts\Capabilities\LayoutWidgetHost` to preview editor widgets, read a rendered widget's placement or find the pages placing a widget; it resolves to `NullLayoutWidgetHost` when nothing provides it |
| `form-submissions`          | Dispatches `FormSubmissionReceived`                                                                                        | Listens to `Capell\Core\Events\Capabilities\FormSubmissionReceived`                                                                                                                                                              |
| `site-access-registrations` | Dispatches `SiteAccessRegistrationApproved`                                                                                | Listens to that Core event                                                                                                                                                                                                       |
| `publishing-workflow`       | Dispatches `PublishingWorkspaceTransitioned` (after commit)                                                                | Listens to that Core event                                                                                                                                                                                                       |
| `campaign-conversions`      | Dispatches `CampaignConversionRecorded`                                                                                    | Listens to that Core event                                                                                                                                                                                                       |

Event payloads are Data objects of scalar values, never the providing package's models, so a queued listener never loads the provider's classes. A Core event listener simply never fires when no installed package provides the capability. Only one package may provide a request-style contract; the registry refuses a second provider and any class that does not implement the contract.

### Consent purposes

A package that loads an embed or third-party script declares each consent purpose it checks with `CapellPrivacy.allows()` and its category, for example `"privacy": { "purposes": { "youtube": "marketing" } }`. See [Privacy consent](../../packages/frontend/docs/privacy-consent.md).

For the full install/audit flow, see [Extension lifecycle](extension-lifecycle.md).

### Scheduled publication

A package model with its own `visible_from` and `visible_until` columns, such as an article or an event, implements `Capell\Core\Contracts\Publishing\SchedulesPublication` and registers its class while the package boots: `resolve(ScheduledPublicationRegistry::class)->register(Article::class)`. Core's scheduled-publication sweep then clears the record's model cache dependencies and purges the surrogate keys it returns from `scheduledPublicationSurrogateKeys()` when it goes live or expires, so the package needs no scheduler of its own. The model needs a morph map alias, because an expiry withdraws the record by its morph type.

A page type with `url_params` also answers addresses below its own, such as `/events/open-day/2027-05-01`. A model that knows which of those exist implements `Capell\Core\Contracts\AnswersPathsBelow`: Core passes it what follows the record's own address, and answers 404 when it returns false.

A record can be open and stay out of lists: it answers at its address, and no site map, search, sitemap, feed or list of pages names it. The package registers a `Capell\Core\Contracts\PublicRead\KeepsRecordsOutOfLists` for the record's type with `PublicListingRegistry`. Core passes it the ids of a whole list and leaves out the ones it returns. Let it implement `KnowsWhetherRecordsStayOutOfLists` as well, so that search keeps its total and page numbers while no record stays out.

A list on a page that is itself closed to strangers follows the same access check as the page. A package that closes pages with a `Capell\Core\Contracts\PublicRead\PublicPageReadEligibility` adds `EvaluatesPageReadsForVisitor` to it: Core passes the request and a batch of pages, and does not store the list.

## Naming

- Actions end in `Action`.
- Data objects end in `Data`.
- Settings classes end in `Settings`.
- Filament pages end in `Page`.
- Service providers live in `src/Providers`.
- User-facing strings go in package translations.
