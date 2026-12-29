<?php

declare(strict_types=1);

use Capell\Core\Actions\Extensions\AuditExtensionContractsAction;
use Capell\Core\Actions\Packages\BuildPackageCapabilityGraphAction;
use Capell\Core\Contracts\Extensions\RegistersExtensionAsset;
use Capell\Core\Contracts\Extensions\RegistersExtensionFrontendComponent;
use Capell\Core\Contracts\Extensions\RegistersExtensionRenderHook;
use Capell\Core\Enums\PackageCapability;
use Capell\Core\Models\Page;
use Capell\Core\Support\Manifest\CapellManifestData;

beforeAll(function (): void {
    if (class_exists('Vendor\\Capability\\Components\\LeadForm')) {
        return;
    }

    eval('
        namespace Vendor\\Capability\\Components {
            class LeadForm implements \\' . RegistersExtensionFrontendComponent::class . ' {
                public static function compatibleCapellApiVersion(): string
                {
                    return "^1.0";
                }
            }
        }

        namespace Vendor\\Capability\\Hooks {
            class TrackingHook implements \\' . RegistersExtensionRenderHook::class . ' {
                public static function compatibleCapellApiVersion(): string
                {
                    return "^1.0";
                }
            }
        }

        namespace Vendor\\Capability\\Assets {
            class ThemeAssets implements \\' . RegistersExtensionAsset::class . ' {
                public static function compatibleCapellApiVersion(): string
                {
                    return "^1.0";
                }
            }
        }
    ');
});

it('builds typed package capability nodes from explicit and derived manifest data', function (): void {
    $graph = BuildPackageCapabilityGraphAction::run([
        'vendor/forms' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/forms',
            surfaces: ['frontend'],
            overrides: [
                'capabilities' => ['public-form', 'legacy-form-runtime'],
                'contributes' => [
                    [
                        'type' => 'frontend-component',
                        'class' => 'Vendor\\Capability\\Components\\LeadForm',
                        'surface' => 'frontend',
                    ],
                    [
                        'type' => 'render-hook',
                        'class' => 'Vendor\\Capability\\Hooks\\TrackingHook',
                        'surface' => 'frontend',
                    ],
                ],
                'performance' => [
                    'cacheSafety' => [
                        'cacheable' => false,
                        'sensitiveOutput' => false,
                    ],
                ],
            ],
        )),
        'vendor/theme' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/theme',
            surfaces: ['frontend'],
            overrides: [
                'capabilities' => ['public-static'],
                'contributes' => [
                    [
                        'type' => 'asset',
                        'class' => 'Vendor\\Capability\\Assets\\ThemeAssets',
                        'surface' => 'frontend',
                    ],
                ],
                'performance' => [
                    'cacheSafety' => [
                        'cacheable' => true,
                        'invalidationSources' => [
                            ['model' => Page::class, 'events' => ['saved']],
                        ],
                    ],
                ],
            ],
        )),
    ]);

    expect($graph->packageHas('vendor/forms', PackageCapability::PublicForm))->toBeTrue()
        ->and($graph->packageHas('vendor/forms', PackageCapability::PublicStatic))->toBeFalse()
        ->and($graph->packageHas('vendor/forms', PackageCapability::RequiresLivewire))->toBeTrue()
        ->and($graph->packageHas('vendor/forms', PackageCapability::RenderHook))->toBeTrue()
        ->and($graph->packageHas('vendor/forms', PackageCapability::FrontendSurface))->toBeTrue()
        ->and($graph->packageHas('vendor/forms', PackageCapability::CacheBlocking))->toBeTrue()
        ->and($graph->capabilitiesFor('vendor/forms'))->toContain(
            PackageCapability::PublicForm,
            PackageCapability::RequiresLivewire,
            PackageCapability::RenderHook,
            PackageCapability::CacheBlocking,
        )
        ->and($graph->unknownFor('vendor/forms'))->toBe(['legacy-form-runtime'])
        ->and($graph->packageHas('vendor/theme', PackageCapability::PublicStatic))->toBeTrue()
        ->and($graph->packageHas('vendor/theme', PackageCapability::FrontendAssets))->toBeTrue()
        ->and($graph->packageHas('vendor/theme', PackageCapability::FrontendSurface))->toBeTrue()
        ->and($graph->packagesWith(PackageCapability::PublicStatic))->toBe(['vendor/theme'])
        ->and($graph->toArray()['unknownCapabilities'])->toBe([
            'vendor/forms' => ['legacy-form-runtime'],
        ]);
});

it('derives frontend runtime and cache capabilities from performance metadata', function (): void {
    $cacheSafePerformance = [
        'cacheSafety' => [
            'cacheable' => true,
            'sensitiveOutput' => false,
        ],
    ];

    $graph = BuildPackageCapabilityGraphAction::run([
        'vendor/livewire-runtime' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/livewire-runtime',
            surfaces: ['frontend'],
            overrides: [
                'performance' => [
                    ...$cacheSafePerformance,
                    'requiresLivewire' => true,
                ],
            ],
        )),
        'vendor/uncacheable' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/uncacheable',
            surfaces: ['frontend'],
            overrides: [
                'performance' => [
                    ...$cacheSafePerformance,
                    'cacheabilityProfile' => 'uncacheable',
                ],
            ],
        )),
        'vendor/public-query-risk' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/public-query-risk',
            surfaces: ['frontend'],
            overrides: [
                'performance' => [
                    ...$cacheSafePerformance,
                    'publicQueryRisk' => true,
                ],
            ],
        )),
        'vendor/static-theme' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/static-theme',
            surfaces: ['frontend'],
            overrides: [
                'performance' => $cacheSafePerformance,
            ],
        )),
    ]);

    expect($graph->packageHas('vendor/livewire-runtime', PackageCapability::RequiresLivewire))->toBeTrue()
        ->and($graph->packageHas('vendor/livewire-runtime', PackageCapability::CacheBlocking))->toBeFalse()
        ->and($graph->packageHas('vendor/uncacheable', PackageCapability::CacheBlocking))->toBeTrue()
        ->and($graph->packageHas('vendor/public-query-risk', PackageCapability::CacheBlocking))->toBeTrue()
        ->and($graph->packageHas('vendor/static-theme', PackageCapability::PublicStatic))->toBeTrue()
        ->and($graph->packageHas('vendor/static-theme', PackageCapability::CacheBlocking))->toBeFalse();
});

it('classifies content widgets as public rendering contributions without redundant surface metadata', function (): void {
    $graph = BuildPackageCapabilityGraphAction::run([
        'vendor/content-widget' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/content-widget',
            surfaces: ['admin'],
            overrides: [
                'contributes' => [[
                    'type' => 'content-widget',
                    'class' => 'Vendor\\ContentWidget\\Widgets\\HeroWidget',
                ]],
                'performance' => [
                    'cacheSafety' => [
                        'cacheable' => true,
                        'sensitiveOutput' => false,
                    ],
                ],
            ],
        )),
    ]);

    expect($graph->packageHas('vendor/content-widget', PackageCapability::PublicStatic))->toBeTrue()
        ->and($graph->packageHas('vendor/content-widget', PackageCapability::CacheBlocking))->toBeFalse();
});

it('audits unknown capabilities and missing typed frontend capability declarations as warnings', function (): void {
    $directory = sys_get_temp_dir() . '/capell-capability-audit-' . bin2hex(random_bytes(6));
    mkdir($directory, recursive: true);

    file_put_contents($directory . '/composer.json', json_encode([
        'name' => 'vendor/capability-audit',
        'autoload' => [
            'psr-4' => [
                'Vendor\\Capability\\' => 'src/',
            ],
        ],
    ], JSON_THROW_ON_ERROR));

    file_put_contents($directory . '/capell.json', json_encode(capellManifestV3Array(
        name: 'vendor/capability-audit',
        surfaces: ['frontend'],
        overrides: [
            'capabilities' => ['legacy-runtime'],
            'contributes' => [
                [
                    'type' => 'frontend-component',
                    'class' => 'Vendor\\Capability\\Components\\LeadForm',
                    'surface' => 'frontend',
                ],
            ],
        ],
    ), JSON_THROW_ON_ERROR));

    $results = collect(AuditExtensionContractsAction::run($directory));
    $unknown = $results->first(static fn (array $result): bool => ($result['context']['capabilities'] ?? null) === ['legacy-runtime']);
    $missing = $results->first(static fn (array $result): bool => array_key_exists('expectedCapabilities', $result['context']));

    expect($unknown['severity'] ?? null)->toBe('warning')
        ->and($missing['severity'] ?? null)->toBe('warning');
});

it('types every capability currently published by the commercial AI packages', function (): void {
    $capabilities = [
        'ai-orchestrator',
        'ai-orchestrator-admin',
        'ai-creator',
        'ai-creator-admin-studio',
        'ai-creator-agent-bridge',
        'ai-creator-background-generation',
        'ai-creator-private-preview',
        'ai-creator-confirmed-apply',
        'agent-bridge',
        'agent-bridge-admin',
        'media-ai',
        'media-ai-admin',
        'media-ai-console',
        'media-ai-batch',
        'media-ai-alt-caption-generation',
        'media-ai-cost-controls',
        'media-ai-missing-alt-workflow',
        'seo-suite',
        'seo-suite-admin',
        'seo-suite-console',
        'seo-suite-frontend',
        'seo-suite-site-discovery-registry',
        'seo-suite-publishing-studio-gates',
        'seo-suite-blog-article-schema',
        'seo-suite-url-manager-redirect-opportunities',
    ];

    foreach ($capabilities as $capability) {
        expect(PackageCapability::tryFrom($capability))
            ->not->toBeNull(sprintf('Missing typed capability [%s].', $capability));
    }
});

it('types the capabilities the marketplace curates for public listings', function (): void {
    $curated = [
        'socials', 'socials-profiles', 'socials-sharing', 'socials-widget', 'socials-registry',
        'blog', 'privacy-safe-content-metrics', 'public-url-registry', 'record-switcher',
        'audience-rules', 'goal-tracking', 'refund-records', 'paid-gated-access-fulfillment', 'site-lockdown',
    ];

    $graph = BuildPackageCapabilityGraphAction::run([
        'vendor/curated' => CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/curated',
            overrides: ['capabilities' => $curated],
        )),
    ]);

    expect($graph->unknownFor('vendor/curated'))->toBe([])
        ->and($graph->packageHas('vendor/curated', PackageCapability::SiteLockdown))->toBeTrue()
        ->and($graph->packagesWith(PackageCapability::Socials))->toBe(['vendor/curated']);
});
