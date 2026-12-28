<?php

declare(strict_types=1);

use Capell\Core\Contracts\Rendering\FrontendResourceContributor;
use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Models\Page;
use Capell\Frontend\Actions\BuildFrontendResourceDebugOverlayPayloadAction;
use Capell\Frontend\Actions\BuildPageFrontendResourceDiagnosticsAction;
use Capell\Frontend\Data\Assets\ExternalResourceSourceData;
use Capell\Frontend\Data\Assets\PublicResourceSourceData;
use Capell\Frontend\Data\PublicRenderPerformanceBudgetResultData;
use Capell\Frontend\Data\PublicRenderPerformanceReportData;

it('builds resource-plan ownership graph diagnostics and budget data for a page', function (): void {
    app()->bind('test.frontend-resource-diagnostics-contributor', fn (): FrontendResourceContributor => new class implements FrontendResourceContributor
    {
        public function resources(FrontendResourceContextData $context): array
        {
            return [new FrontendResourceContributionData(FrontendResourceData::style(
                'capell-app/gallery:styles',
                'capell-app/gallery',
                new PublicResourceSourceData('vendor/gallery/gallery.css'),
            ))];
        }
    });
    app()->tag('test.frontend-resource-diagnostics-contributor', FrontendResourceContributor::TAG);

    $diagnostics = BuildPageFrontendResourceDiagnosticsAction::run(Page::factory()->createOne());
    $galleryAssets = collect($diagnostics['graph']['assets'])
        ->filter(static fn (array $asset): bool => str_ends_with($asset['source'], '/vendor/gallery/gallery.css'))
        ->values();

    expect($diagnostics['context']['page'])->not->toBeNull()
        ->and($galleryAssets)->toHaveCount(1)
        ->and($galleryAssets[0]['package'])->toBe('capell-app/gallery')
        ->and($diagnostics['conflicts'])->toBe([])
        ->and($diagnostics['budgetResult']->passes)->toBeBool();

    $pageHealth = view('capell-admin::pages.frontend-resource-diagnostics', $diagnostics)->render();

    expect($pageHealth)->toContain($galleryAssets[0]['source'])
        ->and($pageHealth)->toContain('capell-app/gallery');
});

it('builds a filtered debug overlay payload from resource diagnostics', function (): void {
    $page = Page::factory()->createOne();

    BuildPageFrontendResourceDiagnosticsAction::mock()
        ->shouldReceive('handle')
        ->once()
        ->with($page)
        ->andReturn([
            'report' => new PublicRenderPerformanceReportData(
                renderingStrategy: 'blade',
                runtimeModules: [],
                assetCounts: ['css' => 2, 'js' => 1],
                byteCounts: ['cssRaw' => 1200, 'cssGzip' => 300, 'jsRaw' => 900, 'jsGzip' => 240],
                surrogateKeys: [],
                assetReasons: [],
            ),
            'budgetResult' => new PublicRenderPerformanceBudgetResultData(
                passes: false,
                failures: ['js budget exceeded'],
            ),
            'conflicts' => [
                ['code' => 'frontend-resource-plan-invalid', 'severity' => 'error', 'message' => 'Two resources share a name.'],
                'ignore non-array conflicts',
            ],
            'graph' => [
                'assets' => [
                    [
                        'source' => 'vendor/a.css',
                        'kind' => 'style',
                        'placement' => 'head',
                        'reasons' => ['theme'],
                    ],
                    'ignore non-array assets',
                ],
            ],
        ]);

    try {
        expect(BuildFrontendResourceDebugOverlayPayloadAction::run($page))->toBe([
            'summary' => [
                'cssAssets' => 2,
                'jsAssets' => 1,
                'cssRawBytes' => 1200,
                'cssGzipBytes' => 300,
                'jsRawBytes' => 900,
                'jsGzipBytes' => 240,
                'budgetPasses' => false,
            ],
            'budgetFailures' => ['js budget exceeded'],
            'conflicts' => [[
                'code' => 'frontend-resource-plan-invalid',
                'severity' => 'error',
                'handle' => null,
                'package' => null,
                'url' => null,
                'message' => 'Two resources share a name.',
            ]],
            'assets' => [[
                'source' => 'vendor/a.css',
                'kind' => 'style',
                'placement' => 'head',
                'reasons' => ['theme'],
            ]],
        ]);
    } finally {
        BuildPageFrontendResourceDiagnosticsAction::clearFake();
    }
});

it('says in the debug overlay which file a conflict is about', function (): void {
    app()->bind('test.frontend-resource-conflict-contributor', fn (): FrontendResourceContributor => new class implements FrontendResourceContributor
    {
        public function resources(FrontendResourceContextData $context): array
        {
            return [new FrontendResourceContributionData(FrontendResourceData::style(
                'capell-app/gallery:remote',
                'capell-app/gallery',
                new ExternalResourceSourceData('https://cdn.example.test/gallery.css'),
            ))];
        }
    });
    app()->tag('test.frontend-resource-conflict-contributor', FrontendResourceContributor::TAG);

    $conflicts = BuildFrontendResourceDebugOverlayPayloadAction::run(Page::factory()->createOne())['conflicts'];

    expect(collect($conflicts)->firstWhere('url', 'https://cdn.example.test/gallery.css'))->toMatchArray([
        'code' => 'external-integrity-missing',
        'severity' => 'warning',
        'handle' => 'capell-app/gallery:remote',
        'package' => 'capell-app/gallery',
    ]);
});
