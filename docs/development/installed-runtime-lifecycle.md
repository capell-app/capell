# Installed runtime lifecycle

Put installed-only application wiring in `protected function bootInstalledRuntime(): void` on `AbstractPackageServiceProvider`. Core activates each provider once per application bootstrap, after its required packages, when it is installed and enabled. The same lifecycle runs after `InstallPackageAction` and `EnablePackageAction`, including providers loaded before installation.

```php
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Override;
use Spatie\LaravelPackageTools\Package;

final class ExampleServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'example';
    public static string $packageName = 'vendor/example';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package->name(self::$name)->hasConfigFile();
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'example');
    }
}
```

Ordinary Laravel providers, including child Admin and Frontend providers, use `RegistersInstalledRuntime`. Enrol the provider from `register()`, with the owning Composer package name and its runtime bucket:

```php
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Illuminate\Support\ServiceProvider;
use Override;

final class ExampleFrontendServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    #[Override]
    public function register(): void
    {
        $this->registerInstalledRuntime('vendor/example', 'frontend');
    }

    protected function bootInstalledRuntime(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'example');
    }
}
```

The trait's abstract method is not a parent-class override: do not put `#[Override]` on its implementation. Use the attribute when overriding the concrete hook inherited from `AbstractPackageServiceProvider`.

## Eligibility, ordering and failures

`InstalledRuntimeLifecycle` is an application singleton. It tracks provider class identity, not a request or job. It checks enabled state before activation; uninstalled, disabled, failed and quarantined packages cannot consume their activation. Package discovery cannot activate runtime. `capell:install` starts with every extension inactive, also over a finished site whose database it empties, and activates each one that is installed from the first package it installs. Its steps run in processes of their own. When a command of the application's own, a seeder or `capell:cloud-bootstrap` calls `capell:install` and goes on, the calling process starts the added packages once the installation has finished: it registers all of them before it starts the first, as at the start of an application. One that fails is logged and named, and the installation still counts as finished. Packages that the installation downloads with Composer are not known in the calling process; what needs them belongs in a new one. Typed into a terminal, `capell:install` ends there and does not load them. Admin adapters stay inactive in the public runtime role. Installation refresh uses `CapellPackageLoader`'s provider and bucket selection and contribution receipt contexts.

Providers enrol during registration. The loader batches enrolment before activation, including when the application has already booted. Required manifest providers must be enrolled or have completed ordinary legacy loading before a dependent can activate. An adopting Composer-discovered main provider in `PackageData::serviceProviderClass` must also enrol, even when all manifest provider buckets are empty; a non-adopting main provider retains its legacy behaviour. Bootstrap refresh callbacks are coalesced; replaying a completed provider callback retains no new application callback and does not rescan active providers. Before Filament constructs a panel, Admin activates enrolled providers so installed pages exist when routes are built. Activation follows `PackageData::getRequirements()` recursively; an unavailable dependency prevents activation, and a dependency cycle raises an exception. Main and preloaded child providers use the same guard. Re-entry during an activation and repeated successful refreshes do not repeat its wiring. Registries frozen at boot are opened through `PackageSurfaceRegistrar::duringPackageInstallation()`.

**Failure scope.** A failed installed-runtime hook cannot be retried in the same application: completed registrations and partial wiring are never replayed. Core denies admin panels because an opaque hook may have only partly installed their security wiring; a panel-only extender or refresh failure denies only that panel, including existing Livewire snapshots and a caught current admin response. Unrelated public HTTP, health/readiness endpoints, console commands, queue jobs, scheduler callbacks and other panels after a panel-only failure keep running; there is no global HTTP middleware.

The panel guard is route middleware. A route-matched listener checks the `filament.` name prefix without resolving services on public routes; unnamed routes receive the guard through panel middleware and synchronisation. Hook-owned routes observed during registration are denied if their package fails, and enabled-state consumers see that package as unavailable only in the failed application. An ordinary public request incurs no lifecycle queries or lifecycle container resolution.

Bootstrap contains recorded hook and panel exceptions so a failed provider cannot prevent Laravel from serving its health route or executing a command. Explicit activation operations for a failed package or bundle still throw before side effects instead of reporting success. Targeted install, enable and refresh of unrelated packages remain available; bootstrap continues independent package activation after recording a failed hook. The original exception text and trace are logged once with package, provider, bucket, step and panel context; the existing Doctor report includes an `installed-runtime` check with recovery instructions. The stored diagnostic contains strings, not exception objects or job traces. Install failures retain the existing persisted package failure record as well.

Lifecycle panel synchronisation defers panels that were already denied before the operation, without replaying their wiring or clearing their denial. It logs the deferral and sends an Admin warning notification with fresh-application recovery instructions. New surfaces on those panels wait for a fresh application; unrelated package state can still become enabled. A new panel failure during a package refresh event still throws and records the triggering package as failed in the application, without logging the same exception twice. That package's install, enable and refresh cannot report success on retry. Direct `InstalledPanelRuntime` activation of a denied panel still refuses replay. The same synchronisation boundary applies to Extensions table refresh after enable, disable or uninstall, and to package refresh events from bundle and Marketplace installation.

PHP-FPM creates a fresh Laravel application for the next request; the in-memory denial belongs only to the failed application. An inherited Octane sandbox retains that denial, so repair the cause and run `php artisan octane:reload` on each serving instance. Restart retained queue and scheduler processes through their existing process managers. Tests cover independent applications and inherited containers; these are not live FPM/Octane reload tests.

Registration is **not transactional**. Arbitrary listeners, scheduled callbacks, gates, shared singleton mutations, or routes registered outside the observed hook cannot be universally revoked or rolled back. Such consumers must check package eligibility at execution time. Hooks that mutate global public middleware or bypass eligibility after partial registration are unsupported: supporting those safely requires declarative, package-owned registrations with execution-time admission (or isolated activation in a disposable application before publishing). Core does not impose a wider outage to compensate for that limitation.

Keep configuration, install commands, metadata and pre-install listeners in their existing early phase. Never capture a request, user, tenant, model instance or job in runtime registration. Resolve those at execution time.

## Marketplace licence manifests and the protected-release bootstrap

Free extensions need to install offline. Paid feature providers may register routes, listeners and commands before Capell can check a receipt if Laravel discovers them directly. Composer discovery applies the runtime role filter. Capell checks licence proof and receipts at its own install and provider-loading boundaries.

| Package class                                                                      | Issuer key pinned                                                                                                                                          | Issuer key set empty                                                         |
| ---------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| Free Capell package with valid signed free proof                                   | Laravel discovers its declared providers. Capell admits it offline if there is no paid evidence, subject to normal lifecycle and role checks.              | Composer discovery and the existing lifecycle rules apply.                   |
| Free Capell package without proof                                                  | Composer discovery still runs. Capell requires verified free proof for the reserved identity.                                                              | The missing proof has no effect.                                             |
| Free Capell package with a forged marker or proof for another version or reference | Capell rejects admission.                                                                                                                                  | The marker has no effect.                                                    |
| Unsigned independent third-party package                                           | Composer discovers its providers. Capell admits it without a catalogue when there is no paid evidence.                                                     | Composer discovery and the existing lifecycle rules apply.                   |
| Independent package with an invalid marker                                         | Capell rejects admission even under an independent name.                                                                                                   | The marker has no effect.                                                    |
| Paid Capell package with the protected bootstrap                                   | Laravel discovers the inert bootstrap. Capell loads feature providers through manifest v3 after the applicable lifecycle and verified receipt checks pass. | The bootstrap registers the release's legacy providers for the runtime role. |
| Paid package missing from the Capell registry                                      | The bootstrap registers no feature providers, so the package stays unloaded.                                                                               | The bootstrap delegates to the legacy providers for the runtime role.        |
| Renamed paid release retaining its marker                                          | The Composer name check fails and Capell rejects admission. Its bootstrap stays inert.                                                                     | The bootstrap delegates to the legacy providers for the runtime role.        |
| Trusted foundation package                                                         | The exact name is exempt from the free-proof requirement. Positive paid evidence still requires a receipt and an invalid marker still blocks admission.    | The existing foundation and lifecycle rules apply.                           |

Place `capell-licence.json` in the Composer package root. The manifest uses `manifest_version` with integer value `1`, `purpose` with value `capell-extension-licence-manifest`, and the fields `composer_name`, `is_paid` (a boolean), `version`, `source_reference`, `issued_at` and `signature`. The signature object carries `algorithm` (`ed25519`), `keyId` and the base64 signature in `value`. Core verifies the signed payload against a pinned Marketplace issuer key and matches the Composer name, exact installed release version and source reference. It uses Composer's installed metadata, including version normalisation. The version declared in `capell.json` has no bearing on this verification.

Positive paid evidence outranks free proof. A paid catalogue entry for the Composer name or a matching paid namespace takes precedence over signed free proof whenever Capell evaluates the package, including an already-installed release that carries valid free proof. A paid flag on a registered package or lifecycle record, or a verified paid manifest, also takes precedence. An issuer reclassification to paid therefore takes effect for installed releases at their next evaluation.

The issuer must never reclassify the Composer name of a shipped free release as paid. New paid offerings use new Composer names or new releases. The signed catalogue supplies optional paid evidence. A missing or expired catalogue supplies no such evidence, and a free catalogue entry does not establish free proof for a reserved identity.

The `capell-app` Composer vendor and packages claiming a `Capell\` autoload namespace, prefix or provider identity are reserved. They need signed free proof to run without a receipt, apart from the five exact foundation names `capell-app/capell`, `capell-app/core`, `capell-app/admin`, `capell-app/frontend` and `capell-app/marketplace`. An invalid marker blocks Capell admission under any identity. An explicit local development allowlist cannot override paid evidence, an invalid marker or the reserved identity check once a key is pinned.

For a paid release, list only a subclass of `Capell\Core\Support\Packages\ProtectedReleaseBootstrapProvider` in `composer.json` under `extra.laravel.providers`. Return the providers the release previously advertised for Laravel discovery from `legacyProviders()`. With empty issuer keys the bootstrap registers that list under the existing runtime role filter. With a pinned key it registers nothing and needs neither the database nor the catalogue. Keep routes, admin wiring, listeners, jobs and commands in the real providers. List those providers in their corresponding `capell.json` provider buckets. For a custom install command, put the provider that declares it in `providers.install` and the command name in `commands.install`. The install action runs `EnforceExtensionAuthorisationAction` before it registers the install bucket and invokes the command.

This is honest-licensing enforcement on a server the site owner controls. Composer metadata is mutable, and the six foundation exemptions are name-based. A complete rename that removes every paid signal can appear independent. Development path installs with a development version or missing release reference fail verification once a key is pinned. There is no licence-file or catalogue enforcement with an empty issuer key set, so the legacy paid-flag and entitlement checks remain in effect.

Every first-party paid release must adopt the protected bootstrap before the production key is pinned in `issuer-keys.json`. Free Capell distributions need a signed manifest before pinning. Signing and shipping `capell-licence.json` with each release is outside this repository.

Routes cached while a receipt was valid can still load on a cold boot after it expires. Cached configuration, package discovery and Filament components can also outlive the provider decision. Retained workers still hold wiring from their original boot. This is an accepted limit of honest licensing. Applying an explicit revocation clears the route cache used by the process applying it. Receipt expiry is evaluated when the receipt is checked.

When pinning an issuer key, when a receipt expires, or when applying a revocation, run these steps on every serving instance for each configured [runtime role](../operations/runtime-roles.md#build-and-deploy):

1. Clear Laravel's route, configuration and compiled discovery caches with `php artisan route:clear`, `php artisan config:clear` and `php artisan clear-compiled`. Clear Filament's component cache with `php artisan filament:clear-cached-components` if Admin is installed.
2. Run `php artisan package:discover` to rebuild package discovery. Rebuild the configuration, Filament and route caches your deployment uses with `php artisan config:cache`, `php artisan filament:cache-components` and `php artisan route:cache` as applicable.
3. Reload Octane and restart retained queue and scheduler processes as described in [Disable, uninstall and retained processes](#disable-uninstall-and-retained-processes).

## Migration and compatibility

Nothing is deprecated by this change. Existing `bootInstalledPackage(): self`, `bootPackage(): self`, Spatie `packageRegistered()` / `packageBooted()`, and provider booted callbacks retain their existing behaviour for providers that do not adopt the new hook. Legacy callbacks may run repeatedly during installation; existing private guards remain necessary until migration. Enable does not introduce legacy callback replays or load previously unloaded non-adopting providers. It loads missing adopters and refreshes their guarded hooks. Installation retains its existing legacy loading behaviour.

Overriding `bootInstalledRuntime()` opts an abstract package provider into the new lifecycle and suppresses its **legacy `bootInstalledPackage()` callback**. Core never calls both installed hooks automatically. It still calls `bootPackage()` and Spatie's hooks as before. Move every installed registration from those other methods and `$this->app->booted()` callbacks into the new hook; Core cannot infer which arbitrary callback bodies are safe to replay or suppress.

For each provider:

1. Keep discovery, configuration and install plumbing in their existing phase.
2. Move installed registrations from `register()`, `boot()`, `packageRegistered()`, `packageBooted()` and application callbacks into `bootInstalledRuntime()`.
3. Migrate child providers separately, using the trait and their actual bucket.
4. Remove private once-only flags and replay callbacks only after all installed wiring has moved. Retain independent conditions, such as theme availability or optional integrations.
5. Raise the package's minimum Core version to the release that introduces this API before shipping the migration. Until that release is known, depend on the reviewed Core commit in the development checkout; do not publish an invented version constraint.

## Surfaces and remaining boundaries

| Surface | In-process behaviour and verification |
| --- | --- |
| Event listeners, schedules and tags | Hook executes once. Existing `Schedule` instances receive `registerSchedule()` callbacks immediately. The parity test compares listener counts, scheduled events and contributor lists without removing duplicates. |
| Policies and gates | Registrations update the current Gate service. The parity test checks both maps. Do not retain request-specific `Gate::forUser()` clones across jobs. |
| Livewire, views and Blade | Their existing registries accept late definitions. The parity test checks exact aliases and view hints. |
| Manifest contributions | Declarations remain an index; they do not execute registration. The fixture resolves its declaration, health-check registry and tagged consumer before activation, then requires the declared class in the actual health-check registry. |
| Tagged registries resolved before installation | `TaggedProviderRegistry` remains live even if the tag was initially empty. Health, publication-readiness, SiteSpec and project-build registries consume appended entries without masking duplicate registrations. Dedicated late-contributor tests cover each. |
| Panel extenders and middleware | Each tagged occurrence applies once. Existing routes are identified by panel middleware or name, including unnamed and compiled routes. Authentication groups are resolved, authentication and tenant middleware are synchronised, and exclusions are checked. Ambiguous security coverage, extender failures and panel registration failures deny the affected panel until a fresh application. No replay of its partially completed extenders is allowed. |
| Livewire security | Core automatically persists resolved extender-added middleware classes and the authentication/tenant chain. Livewire replays the actual updated route pipeline, including its order, parameters and exclusions. Real HTTP snapshot replay tests protect the default `authMiddleware()` API, without requiring consumers to remember `isPersistent: true`. An extender may implement `DeclaresFullPageOnlyMiddleware::fullPageOnlyMiddleware()` to explicitly exclude named middleware classes from Core's automatic persistence. Use this only for full-page behaviour, never authentication or authorisation. Filament records omitted and explicit `isPersistent: false` identically, so that flag alone cannot opt out of Core's safe default; the declaration is required. Do not explicitly persist the same class elsewhere: Livewire's explicit class list is global across panels. |
| Panel pages, resources and widgets | Installed contributions are consumed before fresh panel route construction. Existing panels defer new component membership until a fresh application; they do not offer unroutable navigation or register new Livewire page aliases. Extenders that mutate existing panel topology require a fresh application and fail closed. |
| Ordinary routes | Direct route registration inside the hook works in the current router. Fresh/late parity checks the named route. A cached collection can accept new routes, but `loadRoutesFrom()` deliberately skips its file while Laravel reports cached routes. The shared activation boundary clears persisted route/configuration caches through the existing runtime-refresh stages and verifies removal. Rebuilding remains a deployment operation. |
| Database platform contributors | This registry is deliberately operation-scoped. A current operation retains its existing driver registry; subsequent operations pick up tags. `DatabasePlatformRegistryTest` covers that boundary. Drivers needed to install a package belong in lifecycle-safe bootstrap plumbing. |

**Fresh-application boundary for panel topology.** Core does not replay Filament's route builder in an existing application. Every install, enable and explicit package refresh clears existing Laravel route/configuration caches through `RefreshRouteCacheAction` and `RefreshConfigurationCacheAction` in clear mode, verifies their removal, and clears package/component caches. Component clearing checks both the filesystem deletion result and absence afterwards, including Filament's configured cache directory; an absent cache succeeds without a deletion attempt. The optional Filament command only resets in-memory component state after persisted removal has succeeded. Failure is an incomplete activation exception through the existing CLI, Action and Marketplace failure channels, never plain success. Rebuilding a cache from the old panel topology would retain the original bug.

The Admin install action additionally verifies every panel component cache, then sends a full-page Livewire redirect (`navigate: false`) to Extensions. The next ordinary FPM request constructs routes and navigation from installed contributions. Single-node CLI and queued Marketplace installs cross the same persisted-cache boundary without relying on this UI action. Marketplace's existing operation timeline still reports manual refresh for multi-node deployments and worker reload requirements for Octane. Cache clearing on one node cannot refresh other nodes or an already booted serving application.

Lifecycle activation uses separate strict removal methods for component files and the shared installed-extension and catalogue cache keys. A false backend result for a key that existed prevents success, while an absent key succeeds. Keys are not re-read after deletion because a concurrent request can legitimately repopulate them. General cache, extension and component invalidation remains best-effort, including model hooks, provider quarantine, uninstall and the component-clear command. Explicit runtime refresh checks that compiled-view files and directories are gone after clearing, because the underlying command can report success while a filesystem deletion fails. Temporary migration-manifest cleanup after a failed write remains best-effort: the write failure is already propagated and cannot report lifecycle success.

Octane request sandboxes cannot install or enable packages: ownership is checked before bundle members, state writes, migrations or install Actions. Use the owning deployment/CLI application, refresh caches and reload retained workers before reloading the UI. A redirect alone cannot replace an Octane worker. CLI progress reports explicitly identify pending retained/multi-node activation, and callers must perform those deployment steps; the current void install/enable Action contracts do not attest worker convergence. Rebuilding existing panel route/component topology and proving remote worker convergence remain unsupported.

## Disable, uninstall and retained processes

Disabling or uninstalling does not reset a successful activation. Subsequent unchanged panel synchronisation is permitted in inherited applications; ownership is checked only before applying a new extender, not after completed cleanup. Re-enabling in the same application therefore cannot duplicate registrations. Core changes package state, clears its existing package/component caches where the action already does so, and signals queue workers. Laravel has no general reversible registration transaction: listeners, scheduled callbacks, routes, Gate clones and third-party singletons already held by consumers remain present until the application is replaced.

Put execution-time eligibility checks around callbacks that can run after deactivation, especially scheduled tasks and event listeners. Package-owned caches and consumers need their own supported invalidation path. Deactivation must not be described as universal deregistration.

Completed install, enable, disable and uninstall actions write Laravel's shared `illuminate:queue:restart` timestamp, using the same semantics as `queue:restart`. A bundle install writes once, after the entire outer operation succeeds; failed bundles do not signal success. Boot, request handling and runtime-hook refresh never emit this signal. `RunRuntimeRefreshAction` also runs the `queue:restart` stage, including when an earlier independent refresh stage failed. Workers finish their current job before stopping; use a supervisor to start replacements. The cache store and prefix must be shared with those workers. An array cache only signals the current application and is suitable for tests, not worker propagation.

Octane needs an explicit `php artisan octane:reload` after the lifecycle change and cache refresh. Reload every serving instance. Queue restart does not reload Octane or `schedule:work`. Restart retained scheduler processes through their process manager as well. Never reset `InstalledRuntimeLifecycle` from `FlushResettableState`: an Octane sandbox inherits already registered wiring. A sandbox cannot activate inherited providers whose container still belongs to the original application: Core refuses install and enable before any side effects, and rejects direct activation before hooks run. A rejected sandbox admission does not poison its owning application. Install through the deployment/CLI application, then reload Octane. The lifecycle test verifies this refusal, inherited successful ownership and that independent applications have independent guards. This is not a live Octane server test.

## Reusable package contract

`Capell\Core\Testing\Contracts\InstalledRuntimeContract::assertParity()` accepts a main provider class, an isolated boot factory, a surface snapshot, real installation and refresh callbacks, and mandatory absence/declaration assertions. It compares fresh installed boot with uninstalled boot followed by installation and repeated refresh, and verifies that installation retained the preloaded main provider instance. The factory must explicitly preload Composer-discovered main providers even when the manifest's metadata bucket is empty.

Iterate the packages repository's manifest-derived provider list. Preserve occurrences and ordering in snapshot arrays: no `unique()`, sets or subset assertions. Supply declared-surface checks so two equally incomplete snapshots cannot pass. Include preloaded children and consumers resolved before installation. `InstalledRuntimeParityTest` is the executable example; action integration tests separately cover persisted installation state, migrations, failure and frozen registries.

The [stage 2 provider worklist](installed-runtime-stage-two.md) records the audited companion sources and source-reference differences.

Contract tests need source-local autoload mappings and an isolated application skeleton. A shared Testbench manifest can carry another checkout's absolute package paths even after it is copied. Discard only the copied manifest in an owned skeleton and rediscover it there; never clear the shared skeleton to repair one run. Architecture presets additionally need an independent vendor tree: their real-path filtering can classify symlinked third-party packages as project namespaces.

For host verification with linked dependencies, set a unique `UNIQUE_TEST_TOKEN` for **every** Pest process, including serial runs. Without it, Testbench uses the shared vendor skeleton; focused commands in separate processes can then overwrite one another's provider/cache fixtures. The token creates an owned skeleton under `var/testbench-skeletons/` and cleans it on shutdown.
