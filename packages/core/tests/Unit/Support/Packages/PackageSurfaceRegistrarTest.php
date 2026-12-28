<?php

declare(strict_types=1);

use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Contracts\SettingsSchema;
use Capell\Core\Data\PageTypeData;
use Capell\Core\Enums\AssetComponentEnum;
use Capell\Core\Enums\ExtensionContributionType;
use Capell\Core\Settings\CoreSettings;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Capell\Core\Support\Capabilities\CapabilityRegistry;
use Capell\Core\Support\CapellCoreManager;
use Capell\Core\Support\Components\ComponentRegistry;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptContext;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Capell\Core\Support\OutboundEventRegistry;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Security\SecurityWeaknessRegistry;
use Capell\Core\Support\Settings\SettingsGroupMetadata;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Core\Support\Subscriber\Contracts\Subscriber;
use Capell\Core\Support\Subscriber\SubscriberRegistry;
use Capell\Core\Tests\Support\PackageSurfaceRegistrarTestModel;

it('registers the core surfaces of a package under its own name and returns itself for chaining', function (): void {
    $pageType = new PageTypeData(name: 'widget', model: stdClass::class);
    $models = [PackageSurfaceRegistrarTestModel::Example];
    $receipts = new ExtensionContributionReceiptRegistry;

    app()->instance(ExtensionContributionReceiptRegistry::class, $receipts);
    app()->instance(RecordsExtensionContributionReceipt::class, $receipts);

    $core = new CapellCoreManager;
    $settings = new SettingsSchemaRegistry;
    $subscribers = new SubscriberRegistry;
    app()->instance(SubscriberRegistry::class, $subscribers);
    $metricCollectors = new MetricCollectorRegistry(app());
    $metadata = new SettingsGroupMetadata(group: 'core', label: 'SEO');
    $schemaClass = (new class implements SettingsSchema {})::class;
    $subscriberClass = (new class implements Subscriber
    {
        public function handle(string $event, object $context): void {}
    })::class;

    $registrar = new PackageSurfaceRegistrar(
        $core,
        $settings,
        $metricCollectors,
        new OutboundEventRegistry,
        new BlueprintSubjectRegistry,
        $receipts,
        new SecurityWeaknessRegistry,
        app(),
        new CapabilityRegistry,
    );

    $receipts->rememberNamespaceContext(
        'Capell\\Core',
        ExtensionContributionReceiptContext::foundation('capell-app/core', 'runtime', CapellCoreManager::class),
    );
    $receipts->rememberNamespaceContext(
        'Capell\\Admin',
        ExtensionContributionReceiptContext::foundation('capell-app/admin', 'admin', CapellCoreManager::class),
    );

    $receipts->withContext(
        ExtensionContributionReceiptContext::forPackage('vendor/extension', 'runtime', 'Vendor\\Extension\\ServiceProvider'),
        function () use ($registrar, $pageType, $models, $metadata, $schemaClass, $subscriberClass): void {
            expect($registrar->pageType($pageType))->toBe($registrar)
                ->and($registrar->component('page', 'hero', 'hero-component'))->toBe($registrar)
                ->and($registrar->models($models))->toBe($registrar)
                ->and($registrar->subscriber($subscriberClass))->toBe($registrar)
                ->and($registrar->settingsSchema('core', $schemaClass, 'seo-form'))->toBe($registrar)
                ->and($registrar->settingsClass('core', CoreSettings::class))->toBe($registrar)
                ->and($registrar->settingsMetadata($metadata))->toBe($registrar);
        },
    );

    expect($core->getPageType('widget'))->toBe($pageType)
        ->and($core->getComponent('page', 'hero'))->toBe('hero-component')
        ->and($core->getModels())->toContain(stdClass::class)
        ->and($subscribers->hasSubscriber($subscriberClass))->toBeTrue()
        ->and($settings->getSchema('core', 'seo-form'))->toBe($schemaClass)
        ->and($settings->getSettingsClass('core'))->toBe(CoreSettings::class)
        ->and($settings->getMetadata('core'))->toBe($metadata);

    expect($receipts->all())->toHaveCount(7);
    expect(array_unique(array_map(
        static fn (object $receipt): string => $receipt->ownerPackage . ':' . $receipt->providerBucket,
        $receipts->all(),
    )))->toBe(['vendor/extension:runtime']);

    $modelReceipts = array_values(array_filter(
        $receipts->all(),
        static fn (object $receipt): bool => $receipt->type->value === 'model',
    ));

    expect($modelReceipts)->toHaveCount(1);
    $receipt = $modelReceipts[0];

    expect($receipt->type->value)->toBe('model')
        ->and($receipt->key)->toBe('model:' . stdClass::class)
        ->and($receipt->implementation)->toBe(stdClass::class)
        ->and($receipt->ownerPackage)->toBe('vendor/extension')
        ->and($receipt->providerBucket)->toBe('runtime');
});

it('preserves an active companion context when a registrar bucket hint does not match it', function (): void {
    $receipts = new ExtensionContributionReceiptRegistry;
    $receipts->rememberNamespaceContext(
        'Capell\\Core',
        ExtensionContributionReceiptContext::foundation('capell-app/core', 'runtime', CapellCoreManager::class),
    );
    $receipts->rememberNamespaceContext(
        'Capell\\Admin',
        ExtensionContributionReceiptContext::foundation('capell-app/admin', 'admin', CapellCoreManager::class),
    );

    $receipts->withContext(
        ExtensionContributionReceiptContext::forPackage('vendor/extension', 'runtime', 'Vendor\\Extension\\ServiceProvider'),
        function () use ($receipts): void {
            $receipts->recordFromContext(
                ExtensionContributionType::AdminPage,
                'page:vendor',
                'Vendor\\Extension\\Page',
                CapellCoreManager::class,
                'admin',
            );
        },
    );

    expect($receipts->all())->toHaveCount(1)
        ->and($receipts->all()[0]->ownerPackage)->toBe('vendor/extension')
        ->and($receipts->all()[0]->providerBucket)->toBe('runtime');
});

it('keeps backed enum component receipts aligned with registered names', function (): void {
    $receipts = new ExtensionContributionReceiptRegistry;
    app()->instance(ExtensionContributionReceiptRegistry::class, $receipts);
    app()->instance(RecordsExtensionContributionReceipt::class, $receipts);

    $manager = new CapellCoreManager;

    $receipts->withContext(
        ExtensionContributionReceiptContext::forPackage('vendor/components', 'runtime', 'Vendor\\Provider'),
        function () use ($manager): void {
            $manager->registerComponent(AssetComponentEnum::Card, AssetComponentEnum::Media, 'vendor::media');
        },
    );

    expect($receipts->forPackage('vendor/components'))->toHaveCount(1)
        ->and($receipts->forPackage('vendor/components')[0]->key)->toBe('component:Card:Media');
});

it('canonicalises model interceptor condition order in receipt keys', function (): void {
    $receipts = new ExtensionContributionReceiptRegistry;
    app()->instance(ExtensionContributionReceiptRegistry::class, $receipts);
    app()->instance(RecordsExtensionContributionReceipt::class, $receipts);

    $manager = new CapellCoreManager;

    $receipts->withContext(
        ExtensionContributionReceiptContext::forPackage('vendor/interceptors', 'runtime', 'Vendor\\Provider'),
        function () use ($manager): void {
            $manager->registerModelInterceptor(stdClass::class, stdClass::class, ['tenant' => 'one', 'site' => 'two']);
            $manager->registerModelInterceptor(stdClass::class, stdClass::class, ['site' => 'two', 'tenant' => 'one']);
        },
    );

    expect($receipts->forPackage('vendor/interceptors'))->toHaveCount(1);
});

it('does not receipt rejected first-wins component duplicates', function (): void {
    $receipts = new ExtensionContributionReceiptRegistry;
    app()->instance(ExtensionContributionReceiptRegistry::class, $receipts);
    app()->instance(RecordsExtensionContributionReceipt::class, $receipts);
    app()->instance(ComponentRegistry::class, new ComponentRegistry);

    $manager = new CapellCoreManager;

    $receipts->withContext(
        ExtensionContributionReceiptContext::forPackage('vendor/components', 'runtime', 'Vendor\\Provider'),
        function () use ($manager): void {
            $manager->registerComponent('Widget', 'hero', 'vendor::hero');
            $manager->registerComponent('Widget', 'hero', 'vendor::different-hero');
            $manager->registerComponents('Widget', [
                'card' => 'vendor::card',
                'hero' => 'vendor::different-hero',
            ]);
        },
    );

    expect($receipts->forPackage('vendor/components'))->toHaveCount(2)
        ->and($receipts->forPackage('vendor/components')[0]->implementation)->toBe('vendor::hero')
        ->and($receipts->forPackage('vendor/components')[1]->implementation)->toBe('vendor::card');
});

it('receipts every backed enum component in the direct batch boundary', function (): void {
    $receipts = new ExtensionContributionReceiptRegistry;
    app()->instance(ExtensionContributionReceiptRegistry::class, $receipts);
    app()->instance(RecordsExtensionContributionReceipt::class, $receipts);

    $manager = new CapellCoreManager;

    $receipts->withContext(
        ExtensionContributionReceiptContext::forPackage('vendor/components', 'runtime', 'Vendor\\Provider'),
        function () use ($manager): void {
            $manager->registerComponents(AssetComponentEnum::Card, AssetComponentEnum::cases());
        },
    );

    expect(array_map(
        static fn (object $receipt): string => $receipt->key,
        $receipts->forPackage('vendor/components'),
    ))->toBe([
        'component:Card:Card',
        'component:Card:Media',
        'component:Card:Page',
        'component:Card:Tile',
    ]);
});

it('marks direct foundation component registrations as built-ins', function (): void {
    $receipts = new ExtensionContributionReceiptRegistry;
    app()->instance(ExtensionContributionReceiptRegistry::class, $receipts);
    app()->instance(RecordsExtensionContributionReceipt::class, $receipts);

    (new CapellCoreManager)->registerComponent('Builtin', 'Card', 'capell::asset.index');

    expect($receipts->all())->toHaveCount(1)
        ->and($receipts->all()[0]->ownerPackage)->toBe('capell-app/core')
        ->and($receipts->all()[0]->providerBucket)->toBe('runtime')
        ->and($receipts->all()[0]->foundationBuiltIn)->toBeTrue();
});

it('receipts built-in backed enum component batches with foundation ownership', function (): void {
    $receipts = new ExtensionContributionReceiptRegistry;
    app()->instance(ExtensionContributionReceiptRegistry::class, $receipts);
    app()->instance(RecordsExtensionContributionReceipt::class, $receipts);

    (new CapellCoreManager)->registerComponents(AssetComponentEnum::Card, AssetComponentEnum::cases());

    expect($receipts->all())->toHaveCount(4)
        ->and(array_map(
            static fn (object $receipt): string => $receipt->ownerPackage . ':' . $receipt->providerBucket . ':' . $receipt->implementation,
            $receipts->all(),
        ))->toBe([
            'capell-app/core:runtime:' . AssetComponentEnum::Card->value,
            'capell-app/core:runtime:' . AssetComponentEnum::Media->value,
            'capell-app/core:runtime:' . AssetComponentEnum::Page->value,
            'capell-app/core:runtime:' . AssetComponentEnum::Tile->value,
        ])
        ->and(array_filter(
            $receipts->all(),
            static fn (object $receipt): bool => ! $receipt->foundationBuiltIn,
        ))->toBe([]);
});

it('closes the package-install window when the install lifecycle throws', function (): void {
    $registrar = resolve(PackageSurfaceRegistrar::class);

    expect(fn (): mixed => $registrar->duringPackageInstallation(function () use ($registrar): never {
        expect($registrar->isInstallingPackages())->toBeTrue();

        throw new RuntimeException('Install step failed.');
    }))->toThrow(RuntimeException::class, 'Install step failed.')
        ->and($registrar->isInstallingPackages())->toBeFalse();
});
