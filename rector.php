<?php

declare(strict_types=1);

use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\Carbon\Rector\FuncCall\TimeFuncCallToCarbonRector;
use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodeQuality\Rector\FuncCall\InlineIsAInstanceOfRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\PostInc\PostIncDecToPreIncDecRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessUnionReturnDocblockRector;
use Rector\DeadCode\Rector\If_\ReduceAlwaysFalseIfOrRector;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php81\Rector\FuncCall\NullToStrictStringFuncCallArgRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;
use Rector\Php83\Rector\ClassMethod\AddOverrideAttributeToOverriddenMethodsRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\NoSetupWithParentCallOverrideRector;
use Rector\Privatization\Rector\ClassMethod\PrivatizeFinalClassMethodRector;
use Rector\Privatization\Rector\Property\PrivatizeFinalClassPropertyRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;
use RectorLaravel\Rector\ArrayDimFetch\EnvVariableToEnvHelperRector;
use RectorLaravel\Rector\ArrayDimFetch\ServerVariableToRequestFacadeRector;
use RectorLaravel\Rector\Class_\AddHasFactoryToModelsRector;
use RectorLaravel\Rector\ClassMethod\MakeModelAttributesAndScopesProtectedRector;
use RectorLaravel\Rector\FuncCall\SleepFuncToSleepStaticCallRector;
use RectorLaravel\Rector\FuncCall\ThrowIfAndThrowUnlessExceptionsToUseClassStringRector;
use RectorLaravel\Rector\If_\AbortIfRector;
use RectorLaravel\Rector\If_\ThrowIfRector;
use RectorLaravel\Set\LaravelSetList;
use RectorLaravel\Set\LaravelSetProvider;
use Sinnbeck\DomAssertions\Rector\Rules\AssertElementToAssertContainsElementRule;

$packagePaths = [];
$rectorCacheDirectory = __DIR__ . '/var/rector';

if (! is_dir($rectorCacheDirectory) && ! mkdir($rectorCacheDirectory, 0777, true) && ! is_dir($rectorCacheDirectory)) {
    throw new RuntimeException(sprintf('Unable to create Rector cache directory [%s].', $rectorCacheDirectory));
}

foreach (['config', 'database', 'publishes', 'resources', 'routes', 'src', 'tests'] as $packageDirectory) {
    foreach (glob(__DIR__ . '/packages/*/' . $packageDirectory, GLOB_ONLYDIR) ?: [] as $path) {
        $packagePaths[] = $path;
    }
}

// The pre-commit hook and pull-request CI run Rector on changed files only, while
// the merge queue and main runs process this whole list. Type inference must not
// depend on which files were named: test helpers such as tests/Support/DomQuery.php
// are loaded by require_once, not Composer, so a changed-file run could not see
// their return types and added casts the full run removes. Registering the same
// list as autoload paths gives every run identical reflection.
$analysedPaths = [
    __DIR__ . '/rector.php',
    ...(glob(__DIR__ . '/packages/*/rector.php') ?: []),
    ...$packagePaths,
    __DIR__ . '/scripts',
    __DIR__ . '/tests',
];

$configuration = RectorConfig::configure();

// Rector 2.9 removed set providers; its composer-based Laravel sets replace them. Older Rector still needs the provider.
$configuration = method_exists($configuration, 'withSetProviders')
    ? $configuration->withSetProviders(LaravelSetProvider::class)
    : $configuration->withComposerBased(laravel: true);

return $configuration
    ->withSets([
        LaravelSetList::LARAVEL_ARRAYACCESS_TO_METHOD_CALL,
        LaravelSetList::LARAVEL_ARRAY_STR_FUNCTION_TO_STATIC_CALL,
        LaravelSetList::LARAVEL_CODE_QUALITY,
        LaravelSetList::LARAVEL_COLLECTION,
        LaravelSetList::LARAVEL_CONTAINER_STRING_TO_FULLY_QUALIFIED_NAME,
        LaravelSetList::LARAVEL_ELOQUENT_MAGIC_METHOD_TO_QUERY_BUILDER,
        LaravelSetList::LARAVEL_FACADE_ALIASES_TO_FULL_NAMES,
        LaravelSetList::LARAVEL_FACTORIES,
        LaravelSetList::LARAVEL_IF_HELPERS,
        LaravelSetList::LARAVEL_LEGACY_FACTORIES_TO_CLASSES,
    ])
    ->withImportNames(
        removeUnusedImports: true,
    )
    ->withCache(
        cacheDirectory: $rectorCacheDirectory . '/files',
        cacheClass: FileCacheStorage::class,
        containerCacheDirectory: $rectorCacheDirectory,
    )
    ->withPaths($analysedPaths)
    ->withAutoloadPaths($analysedPaths)
    // As many workers as the heavy run holds slots (two outside heavy); CAPELL_RECTOR_WORKERS overrides it.
    ->withParallel(
        timeoutSeconds: 600,
        maxNumberOfProcess: max(1, (int) (getenv('CAPELL_RECTOR_WORKERS') ?: count((array) (json_decode((string) getenv('HEAVY_SLOT_OWNER'), true)['slots'] ?? [])) ?: 2)),
        jobSize: 8,
    )
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        privatization: true,
        instanceOf: true,
        earlyReturn: true,
        carbon: true,
        rectorPreset: true,
        phpunitCodeQuality: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
        symfonyConfigs: true,
    )
    ->withRules([
        // Rector 2.9 no longer ships this rule; naming a rule that does not exist is an error.
        ...(class_exists(AddOverrideAttributeToOverriddenMethodsRector::class) ? [AddOverrideAttributeToOverriddenMethodsRector::class] : []),
        AssertElementToAssertContainsElementRule::class,
    ])
    ->withSkip([
        // A migration or settings migration a release has shipped must never change
        // (scripts/guards/migration-edit-guard.py), so no tool may rewrite one: a rule
        // that started to would fail the Rector check while the guard refused its fix.
        __DIR__ . '/packages/*/database/migrations/*',
        __DIR__ . '/packages/*/database/settings/*',
        // SiteScope keeps its former opt-out argument so installed extensions
        // using named arguments continue to load; it can no longer disable access.
        RemoveUnusedPublicMethodParameterRector::class => [
            __DIR__ . '/packages/admin/src/Support/SiteScope.php',
        ],
        // Skipping a rule Rector 2.9 no longer ships is an error, so skip it only where it exists.
        ...(class_exists(PostIncDecToPreIncDecRector::class) ? [PostIncDecToPreIncDecRector::class] : []),
        AddTypeToConstRector::class,
        PrivatizeFinalClassPropertyRector::class,
        // Filament and Livewire call hooks such as beforeValidate() from a parent class, and Rector makes them private there.
        PrivatizeFinalClassMethodRector::class,
        ReadOnlyClassRector::class,
        // Backup process exceptions retain environment variables such as database
        // passwords. Keep them out of the public exception chain after extracting
        // a deliberately sanitized operator-facing message.
        ThrowWithPreviousExceptionRector::class => [
            __DIR__ . '/packages/core/src/Support/Backup/Drivers/MySqlDatabaseBackupDriver.php',
            __DIR__ . '/packages/core/src/Support/Backup/Drivers/PostgresDatabaseBackupDriver.php',
        ],
        RemoveUselessVarTagRector::class => [
            __DIR__ . '/packages/admin/src/Settings/AdminSettings.php',
            __DIR__ . '/packages/core/src/ThemeStudio/Settings/ThemeStudioSettings.php',
        ],
        RemoveUselessUnionReturnDocblockRector::class => [
            __DIR__ . '/packages/admin/src/Filament/Pages/UpgradePage.php',
        ],
        RemoveUselessReturnTagRector::class => [
            __DIR__ . '/packages/core/src/Support/Models/ModelInterceptorRegistry.php',
        ],
        // False positive against a PHP 8 named argument: this rule misreads
        // `allowFragmentCapture: false` as an extra argument beyond the
        // method's declared parameters and proposes deleting it, but the
        // parameter is genuinely read in the method body and its default is
        // `true` — removing the explicit `false` here would silently enable
        // fragment capture during rehydration instead of suppressing it.
        RemoveExtraParametersRector::class => [
            __DIR__ . '/packages/frontend/src/Support/Render/RenderHookRegistry.php',
        ],
        UseClassKeywordForClassNameResolutionRector::class => [
            // These strings are PHP source for generated User fixtures: a
            // ::class concatenation would change the source under test.
            __DIR__ . '/packages/core/tests/Feature/Install/Patches/UserModelPatchTest.php',
            __DIR__ . '/packages/core/tests/Unit/Support/Patching/RootRouteEditorTest.php',
        ],
        StringClassNameToClassConstantRector::class => [
            // Only one activitylog major exists at runtime. Keep absent-major
            // names as strings; fixture source also requires its leading slash.
            __DIR__ . '/packages/core/src/Support/Activity/ActivityLogCompat.php',
            __DIR__ . '/packages/core/tests/Unit/Support/Activity/ActivityLogCompatTest.php',
            __DIR__ . '/packages/core/src/Support/Install/Patches/UserModelPatch.php',
            // Core does not require Admin, so the plugin it writes into a host panel stays a string.
            __DIR__ . '/packages/core/src/Support/Install/Patches/EmbeddedPanelPluginPatch.php',
            // Volt is the application's own choice; Admin does not require it.
            __DIR__ . '/packages/admin/src/Support/VoltRouteComponent.php',
            __DIR__ . '/packages/core/tests/Feature/Install/Patches/UserModelPatchTest.php',
            __DIR__ . '/packages/core/src/Actions/Extensions/BuildExtensionSurfaceCatalogAction.php',
            // Tests of @deprecated 1.x adapters live under a Legacy/ directory and
            // name the adapter by string FQCN (see tests/Support/LegacyAdapter.php):
            // a ::class reference fails the deprecations gate, so Rector must not
            // rewrite the string back. Goes away with the adapters in 2.0.
            '*/tests/*/Legacy/*',
            // These production compatibility boundaries deliberately keep
            // deprecated class names as strings for PHPStan's separate
            // deprecation analysis; the relative entries match the changed
            // file wrapper's input paths.
            'packages/admin/src/Providers/AdminServiceProvider.php',
            'packages/admin/src/Support/Media/LegacyAwareAdminMediaFieldFactory.php',
            'packages/core/src/Providers/CapellServiceProvider.php',
            // Filament marks its download authentication middleware @internal, so PHPStan refuses
            // AuthenticateDownload::class; the name stays a string (it also predates Filament 5.12.1).
            __DIR__ . '/packages/admin/src/Enums/TransferDownloadEnum.php',
            'packages/admin/src/Enums/TransferDownloadEnum.php',
        ],
        // PHPUnit's setUp is an inherited method and must retain its Override attribute.
        NoSetupWithParentCallOverrideRector::class => [
            __DIR__ . '/packages/admin/tests/Unit/Filament/Plugin/InstalledPanelRuntimeRouteCoverageTest.php',
            'packages/admin/tests/Unit/Filament/Plugin/InstalledPanelRuntimeRouteCoverageTest.php',
        ],
        ...(class_exists(AddOverrideAttributeToOverriddenMethodsRector::class) ? [AddOverrideAttributeToOverriddenMethodsRector::class => [
            // Two of its methods override version 4 of the activity log only. With version 5 the attribute is a fatal error.
            __DIR__ . '/packages/core/src/Support/Activity/EarlierLogOptions.php',
        ]] : []),
        InlineIsAInstanceOfRector::class => [
            __DIR__ . '/packages/admin/src/Support/Media/LegacyAwareAdminMediaFieldFactory.php',
            'packages/admin/src/Support/Media/LegacyAwareAdminMediaFieldFactory.php',
        ],
        NarrowObjectReturnTypeRector::class => [
            __DIR__ . '/packages/core/src/Support/Models/ModelInterceptorRegistry.php',
        ],
        AbortIfRector::class => [
            __DIR__ . '/packages/frontend/src/Livewire/Page/Sitemap.php',
        ],
        MakeModelAttributesAndScopesProtectedRector::class => [
            // The child implements the installed activity contract. Its v4
            // interface requires these inherited scopes to remain public.
            __DIR__ . '/tests/fixtures/Activity/ActivityRecord.php',
            __DIR__ . '/packages/core/src/Enums/Attribute/EnumAttributeHelper.php',
        ],
        // Hand-written test doubles have no factory, and adding the trait only
        // trades a Rector suggestion for a PHPStan missing-generic-type error.
        AddHasFactoryToModelsRector::class => [
            __DIR__ . '/packages/admin/tests/Fixtures/Models',
            __DIR__ . '/packages/admin/tests/Unit/Support/Pages/Fixtures',
            __DIR__ . '/packages/frontend/tests/Fixtures/ScheduledPublicationEntry.php',
        ],
        // Fixture properties here are read via reflection by SingletonLifetimeGuard,
        // which Rector cannot see, so it treats them as unused and deletes them.
        RemoveUnusedPrivatePropertyRector::class => [
            __DIR__ . '/packages/core/tests/Unit/Octane/SingletonLifetimeInventoryTest.php',
        ],
        EnvVariableToEnvHelperRector::class => [
            __DIR__ . '/packages/core/tests/Integration/Actions/RemovePackageActionComposerConsumerTest.php',
            // Seeds and restores the raw superglobals a child process inherits; Env::get() would hide the bug it proves.
            __DIR__ . '/tests/Unit/WorkerCompiledViewPathTest.php',
        ],
        // Everything under scripts/ is a framework-free executable. The cold-install
        // fixture validates CLI arguments before loading its temporary application's
        // Composer autoloader. Neither context has Laravel helpers or facades available.
        // scripts/release.php even ships its own throw_if() polyfill, which ThrowIfRector
        // rewrites into an unbounded self-call.
        ServerVariableToRequestFacadeRector::class => [
            // Asks when the process started. A worker that draws a page has that page's request behind the facade.
            __DIR__ . '/packages/core/src/Support/Console/StoredCommandList.php',
            __DIR__ . '/packages/core/tests/Integration/Actions/RemovePackageActionComposerConsumerTest.php',
            __DIR__ . '/packages/core/tests/fixtures/cold-cloud-install-provider.php',
            __DIR__ . '/scripts',
            // Reads the PHPUnit command line before any application exists, so the Request facade is unavailable.
            __DIR__ . '/tests/Support/ComposerLockedConstraintGuard.php',
            // Seeds the raw $_SERVER value a child process inherits; the Request facade reads a different copy.
            __DIR__ . '/tests/Unit/WorkerCompiledViewPathTest.php',
        ],
        ThrowIfRector::class => [
            __DIR__ . '/packages/core/tests/fixtures/cold-cloud-install-provider.php',
            // Reached from Composer autoload "files", which can load before Laravel's helpers.
            __DIR__ . '/packages/core/src/Support/Activity/ActivityLogCompat.php',
            __DIR__ . '/scripts',
        ],
        ThrowIfAndThrowUnlessExceptionsToUseClassStringRector::class => [
            __DIR__ . '/scripts',
        ],
        SleepFuncToSleepStaticCallRector::class => [
            __DIR__ . '/scripts',
        ],
        TimeFuncCallToCarbonRector::class => [
            __DIR__ . '/scripts',
        ],
        // The retry loop here tolerates a concurrent process removing the view cache
        // out from under it, so the is_dir() checks are race guards rather than dead
        // code. Rector reads them single-threaded and folds them away.
        ReduceAlwaysFalseIfOrRector::class => [
            __DIR__ . '/scripts/clear-phpunit-views.php',
        ],
        RemoveAlwaysTrueIfConditionRector::class => [
            __DIR__ . '/scripts/clear-phpunit-views.php',
        ],
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class => [
            __DIR__ . '/packages/admin/tests/Feature/Filament/Pages/ExtensionsPageTest.php',
            __DIR__ . '/packages/admin/tests/Feature/Filament/Resources/Theme/Pages/ManageThemesTest.php',
            __DIR__ . '/packages/marketplace/tests/Feature/Filament/MarketplacePackageOperationsPageTest.php',
        ],
        NullToStrictStringFuncCallArgRector::class => [
            __DIR__ . '/packages/core/src/Console/Commands/PublishComponentsCommand.php',
            __DIR__ . '/packages/core/src/Testing/ExtensionTestHarness.php',
            __DIR__ . '/packages/core/src/Support/Sitemap/XmlSitemapGenerator.php',
            __DIR__ . '/packages/frontend/src/Livewire/Page/Sitemap.php',
        ],
        // This release checker is an intentionally framework-free executable. Changed-file
        // Rector must not introduce Laravel facades or runtime-dependent rewrites into it.
        __DIR__ . '/scripts/check-stable-extension-api.php',
        __DIR__ . '/tests/.pest',
    ])
    ->withPhpSets();
