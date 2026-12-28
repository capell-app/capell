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
use Illuminate\Support\Facades\File;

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
        ->and($diagnostics['budgetResult']->passes)->toBe($diagnostics['budgetResult']->failures === []);

    $pageHealth = view('capell-admin::pages.frontend-resource-diagnostics', $diagnostics)->render();

    expect($pageHealth)->toContain($galleryAssets[0]['source'])
        ->and($pageHealth)->toContain('capell-app/gallery');
});

it('tells the debug overlay what a page loads, how heavy it is and what is wrong with it', function (): void {
    $page = Page::factory()->createOne();
    $before = BuildFrontendResourceDebugOverlayPayloadAction::run($page);
    $style = 'capell-overlay-' . bin2hex(random_bytes(4)) . '.css';
    File::put(public_path($style), $css = str_repeat('.overlay{color:red}', 200));

    app()->bind('test.frontend-resource-overlay-contributor', fn (): FrontendResourceContributor => new readonly class($style) implements FrontendResourceContributor
    {
        public function __construct(private string $style) {}

        public function resources(FrontendResourceContextData $context): array
        {
            return [
                new FrontendResourceContributionData(FrontendResourceData::style('capell-app/gallery:styles', 'capell-app/gallery', new PublicResourceSourceData($this->style))),
                // A script from elsewhere, with nothing to check that it is still the same script.
                new FrontendResourceContributionData(FrontendResourceData::classicScript('capell-app/gallery:script', 'capell-app/gallery', new ExternalResourceSourceData('https://cdn.example.test/gallery.js'))),
            ];
        }
    });
    app()->tag('test.frontend-resource-overlay-contributor', FrontendResourceContributor::TAG);

    try {
        $payload = BuildFrontendResourceDebugOverlayPayloadAction::run($page);
    } finally {
        File::delete(public_path($style));
    }

    $assets = collect($payload['assets']);
    $script = $assets->firstWhere('source', 'https://cdn.example.test/gallery.js');

    expect($payload['summary']['cssAssets'])->toBe($before['summary']['cssAssets'] + 1)
        ->and($payload['summary']['jsAssets'])->toBe($before['summary']['jsAssets'] + 1)
        ->and($payload['summary']['cssRawBytes'])->toBe($before['summary']['cssRawBytes'] + strlen($css))
        ->and($payload['summary']['cssGzipBytes'])->toBeGreaterThan($before['summary']['cssGzipBytes'])
        ->and($payload['summary']['cssGzipBytes'])->toBeLessThan($payload['summary']['cssRawBytes'])
        // The page may load no script and no more than a little CSS.
        ->and($payload['summary']['budgetPasses'])->toBeFalse()
        ->and(count($payload['budgetFailures']))->toBeGreaterThan(1)
        ->and($payload['conflicts'])->toHaveCount(count($before['conflicts']) + 1)
        ->and($assets->contains(static fn (array $asset): bool => str_ends_with((string) $asset['source'], '/' . $style)))->toBeTrue()
        ->and($script['placement'] ?? null)->toBe('head')
        ->and($script['kind'] ?? null)->toBeString();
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
