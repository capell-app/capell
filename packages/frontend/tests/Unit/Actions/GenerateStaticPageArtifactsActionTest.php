<?php

declare(strict_types=1);

use Capell\Core\Actions\PublicRead\RecordPublicReadEligibilityChangeAction;
use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Contracts\PublicRead\SchedulesPublicReadTransitions;
use Capell\Core\Contracts\SiteAccessPolicyProvider;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Data\SiteAccessContextData;
use Capell\Core\Data\SiteAccessPolicyData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Term;
use Capell\Core\Models\Theme;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Core\Support\SiteAccess\SiteAccessPolicyRegistry;
use Capell\Frontend\Actions\BuildPublicPageRenderDataAction;
use Capell\Frontend\Actions\BuildStaticPageArtifactMetadataAction;
use Capell\Frontend\Actions\GenerateStaticPageArtifactsAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\PublicRenderDataContributor;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\PublicPageRenderData;
use Capell\Frontend\Data\PublicRenderDataCacheDependencyData;
use Capell\Frontend\Data\PublicRenderDataContributionData;
use Capell\Frontend\Data\PublicRenderDataContributionMetadataData;
use Capell\Frontend\Data\StaticPageArtifactSourceData;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Capell\Frontend\Tests\Support\PublishesStaticArtefacts;
use Carbon\CarbonImmutable;
use Composer\InstalledVersions;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;

afterEach(function (): void {
    File::deleteDirectory(resolve(StaticPageArtifactStore::class)->root());
    app()->forgetInstance(SiteAccessPolicyRegistry::class);
});

it('gates checking an export made with another Livewire version', function (?string $version, string $command, array $arguments): void {
    $store = resolve(StaticPageArtifactStore::class);
    $store->writeManifest(['livewire_version' => $version, 'artifacts' => []]);

    $previousBytes = File::get($store->manifestPath());

    expect(Artisan::call($command, $arguments))->toBe(1)
        ->and(Artisan::output())->toContain('capell:generate-html', 'Livewire')
        ->and(File::get($store->manifestPath()))->toBe($previousBytes);
})->with([
    [null, 'capell:generate-html', ['--check' => true]],
    ['4.4.8.0', 'capell:generate-html', ['--check' => true]],
]);

it('does not certify legacy HTML that has no export manifest', function (): void {
    $store = resolve(StaticPageArtifactStore::class);
    PublishesStaticArtefacts::write(fn (PublicArtefactPermit $permit) => $store->putHtml($permit, 'legacy/index.html', '<html>Old snapshot</html>'));

    expect(Artisan::call('capell:generate-html', ['--check' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Livewire')
        ->and(File::get($store->root() . '/legacy/index.html'))->toBe('<html>Old snapshot</html>');
});

it('does not relabel an old export tree after generating only selected pages', function (bool $limitSite): void {
    [, $site, $renderData] = staticPageArtifactsRenderData('/current-static-test');
    app()->instance(Kernel::class, staticExportKernel($renderData));
    $store = resolve(StaticPageArtifactStore::class);
    $store->writeManifest(['livewire_version' => '4.4.8.0', 'artifacts' => []]);

    $previousBytes = File::get($store->manifestPath());

    expect(fn (): array => GenerateStaticPageArtifactsAction::run(
        siteId: $limitSite ? $site->id : null,
        urls: $limitSite ? [] : ['/current-static-test'],
    ))->toThrow(RuntimeException::class, 'capell:generate-html')
        ->and(File::get($store->manifestPath()))->toBe($previousBytes)
        ->and(File::exists($store->root() . '/https.example.test/current-static-test/index.html'))->toBeFalse();
})->with([false, true]);

it('rebuilds the complete export before certifying the installed Livewire version', function (): void {
    [, , $renderData] = staticPageArtifactsRenderData('/current-static-test');
    app()->instance(Kernel::class, staticExportKernel($renderData));
    $store = resolve(StaticPageArtifactStore::class);
    $store->writeManifest(['livewire_version' => '4.4.8.0', 'artifacts' => []]);
    PublishesStaticArtefacts::write(fn (PublicArtefactPermit $permit) => $store->putHtml($permit, 'retired-host/removed-page/index.html', '<html>Old snapshot</html>'));
    File::put($store->root() . '/asset.txt', 'Keep this asset');

    expect(Artisan::call('capell:generate-html'))->toBe(0)
        ->and($store->readManifest()['livewire_version'] ?? null)->toBe(InstalledVersions::getVersion('livewire/livewire'))
        ->and(File::exists($store->root() . '/retired-host/removed-page/index.html'))->toBeFalse()
        ->and(File::get($store->root() . '/https.example.test/current-static-test/index.html'))->toBe('<html>Static</html>')
        ->and(File::get($store->root() . '/asset.txt'))->toBe('Keep this asset')
        ->and(Artisan::call('capell:generate-html', ['--check' => true]))->toBe(0);
});

it('allows version checks when no static export exists', function (): void {
    expect(Artisan::call('capell:generate-html', ['--check' => true]))->toBe(0);
});

it('keeps version checks clean after purging a site that never exported', function (): void {
    $store = resolve(StaticPageArtifactStore::class);
    File::deleteDirectory($store->root());

    expect(Artisan::call('capell:generate-html', ['--check' => true]))->toBe(0);

    $store->purgeSite(1);

    expect(Artisan::call('capell:generate-html', ['--check' => true]))->toBe(0)
        ->and(File::exists($store->manifestPath()))->toBeFalse();
});

it('fails incomplete static exports without replacing the previous manifest', function (bool $includeSuccessfulPage): void {
    staticPageArtifactsRenderData('/failed-static-test');
    $urls = ['/failed-static-test'];

    if ($includeSuccessfulPage) {
        staticPageArtifactsRenderData('/successful-static-test', 'successful.example.test');
        $urls[] = '/successful-static-test';
    }

    $store = resolve(StaticPageArtifactStore::class);
    $previousManifest = ['generated_at' => 'previous-generation', 'livewire_version' => InstalledVersions::getVersion('livewire/livewire'), 'artifacts' => [['file' => 'previous/index.html']]];
    PublishesStaticArtefacts::write(fn (PublicArtefactPermit $permit) => $store->putHtml($permit, 'previous/index.html', '<html>Previous valid export</html>'));
    $store->writeManifest($previousManifest);

    $previousBytes = File::get($store->manifestPath());

    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->andReturnUsing(fn (Request $request): Response => new Response(
        '<html>Rendered page</html>',
        $request->getPathInfo() === '/failed-static-test' ? 500 : 200,
    ));
    $kernel->shouldReceive('terminate');
    app()->instance(Kernel::class, $kernel);

    expect(Artisan::call('capell:generate-html', ['--url' => $urls]))->toBe(1)
        ->and(Artisan::output())->toContain('/failed-static-test', 'HTTP 500')
        ->not->toContain('Generated ');

    expect(File::get($store->manifestPath()))->toBe($previousBytes)
        ->and($store->readManifest())->toBe($previousManifest)
        ->and(File::get($store->root() . '/previous/index.html'))->toBe('<html>Previous valid export</html>');
})->with([false, true]);

it('reports each required URL whose static response failed', function (int $status): void {
    staticPageArtifactsRenderData('/first-failed-static-test');
    staticPageArtifactsRenderData('/second-failed-static-test', 'second.example.test');
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->andReturn(new Response('', $status));
    $kernel->shouldReceive('terminate');
    app()->instance(Kernel::class, $kernel);

    try {
        GenerateStaticPageArtifactsAction::run(urls: ['/first-failed-static-test', '/second-failed-static-test']);
        test()->fail('An incomplete export must fail its caller.');
    } catch (RuntimeException $runtimeException) {
        expect($runtimeException->getMessage())->toContain('/first-failed-static-test', '/second-failed-static-test', 'HTTP ' . $status);
    }

    expect(File::exists(resolve(StaticPageArtifactStore::class)->manifestPath()))->toBeFalse();
})->with([302, 404, 500]);

it('fails explicit exports when requested URLs are missing or ineligible', function (): void {
    [$disabledPage] = staticPageArtifactsRenderData('/disabled-static-test', 'disabled.example.test');
    [$unpublishedPage] = staticPageArtifactsRenderData('/unpublished-static-test', 'unpublished.example.test');
    [$redirectPage] = staticPageArtifactsRenderData('/redirect-static-test', 'redirect.example.test');

    PageUrl::query()
        ->where('pageable_type', $disabledPage->getMorphClass())
        ->where('pageable_id', $disabledPage->getKey())
        ->update(['status' => false]);
    $unpublishedPage->update(['visible_from' => Date::now()->addDay()]);
    PageUrl::query()
        ->where('pageable_type', $redirectPage->getMorphClass())
        ->where('pageable_id', $redirectPage->getKey())
        ->update(['type' => UrlTypeEnum::Redirect]);

    $requestedUrls = [
        '/missing-static-test',
        '/disabled-static-test',
        '/unpublished-static-test',
        '/redirect-static-test',
    ];
    $store = resolve(StaticPageArtifactStore::class);
    $previousManifest = ['generated_at' => 'previous-generation', 'livewire_version' => InstalledVersions::getVersion('livewire/livewire'), 'artifacts' => [['file' => 'previous/index.html']]];
    $store->writeManifest($previousManifest);
    $previousBytes = File::get($store->manifestPath());
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->never();
    app()->instance(Kernel::class, $kernel);

    expect(Artisan::call('capell:generate-html', ['--url' => $requestedUrls]))->toBe(1)
        ->and(Artisan::output())->toContain(...$requestedUrls)
        ->not->toContain('Generated ')
        ->and(File::get($store->manifestPath()))->toBe($previousBytes)
        ->and($store->readManifest())->toBe($previousManifest);
});

it('fails an explicit export when the requested URL belongs to another site', function (): void {
    [, $selectedSite] = staticPageArtifactsRenderData('/selected-site-static-test', 'selected.example.test');
    staticPageArtifactsRenderData('/other-site-static-test', 'other.example.test');
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->never();
    app()->instance(Kernel::class, $kernel);

    expect(Artisan::call('capell:generate-html', [
        '--site' => $selectedSite->getKey(),
        '--url' => ['/other-site-static-test'],
    ]))->toBe(1)
        ->and(Artisan::output())->toContain('/other-site-static-test')
        ->not->toContain('Generated ')
        ->and(File::exists(resolve(StaticPageArtifactStore::class)->manifestPath()))->toBeFalse();
});

it('retains the previous manifest when its atomic publication fails', function (): void {
    $store = resolve(StaticPageArtifactStore::class);
    $store->writeManifest(['artifacts' => [['file' => 'previous/index.html']]]);

    $previousBytes = File::get($store->manifestPath());
    File::partialMock()->shouldReceive('move')->once()->andReturn(false);

    expect(fn () => $store->writeManifest(['artifacts' => []]))->toThrow(RuntimeException::class, 'manifest.json');
    expect(File::get($store->manifestPath()))->toBe($previousBytes);
});

it('rejects failed and partial artifact writes', function (int|false $bytesWritten): void {
    $store = resolve(StaticPageArtifactStore::class);
    File::partialMock()->shouldReceive('put')->once()->andReturn($bytesWritten);

    expect(fn (): bool => PublishesStaticArtefacts::write(fn (PublicArtefactPermit $permit) => $store->putHtml($permit, 'failed/index.html', '<html>Required content</html>')))
        ->toThrow(RuntimeException::class, 'failed/index.html');

    expect(File::exists($store->root() . '/failed/index.html'))->toBeFalse();
})->with([false, 3]);

it('prohibits static generation when a site access provider protects the host', function (): void {
    [, $site] = staticPageArtifactsRenderData('/protected-static-test');
    resolve(SiteAccessPolicyRegistry::class)->register(new class implements SiteAccessPolicyProvider
    {
        public function key(): string
        {
            return 'protected-static-test';
        }

        public function resolve(SiteAccessContextData $context): SiteAccessPolicyData
        {
            return new SiteAccessPolicyData(active: true, methods: ['shared_password']);
        }
    });

    expect(fn (): array => GenerateStaticPageArtifactsAction::run(
        siteId: $site->id,
        urls: ['/protected-static-test'],
    ))->toThrow(RuntimeException::class, 'Static generation is prohibited for protected site host');
});

it('generates static html artifacts and writes a metadata manifest for published urls', function (): void {
    config()->set('cache.default', 'array');

    [$page, $site, $renderData] = staticPageArtifactsRenderData('/static-test');

    app()->instance(Kernel::class, new readonly class($renderData) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);

            return new Response('<html>Static</html>', Response::HTTP_OK, ['surrogate-key' => $this->renderData->surrogateKeys[0]]);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($manifest['livewire_version'] ?? null)->toBe(InstalledVersions::getVersion('livewire/livewire'))
        ->and($manifest['artifacts'])->toHaveCount(1)
        ->and($manifest['artifacts'][0]['file'])->toBe('https.example.test/static-test/index.html')
        ->and($manifest['artifacts'][0]['surrogateKeys'])->toBe([])
        ->and($manifest['artifacts'][0]['headers'])->not->toHaveKey('surrogate-key')
        ->and($manifest['artifacts'][0]['dependencies'])->toHaveKey('fingerprint')
        ->and(File::get($store->root() . '/https.example.test/static-test/index.html'))->toBe('<html>Static</html>')
        ->and($store->readManifest()['artifacts'])->toHaveCount(1)
        ->and(json_encode($store->readManifest(), JSON_THROW_ON_ERROR))->not->toContain('page-' . $page->id)
        ->and(json_encode($store->readManifest(), JSON_THROW_ON_ERROR))->not->toContain('"id":' . $page->id);
});

it('fingerprints the page, site, language, layout and theme the request rendered into the artifact manifest', function (): void {
    config()->set('cache.default', 'array');

    [$page, $site, $renderData, $language] = staticPageArtifactsRenderData('/rendered-models-static-test');
    $layout = Layout::factory()->createOne();
    $theme = expectPresent($site->theme);

    app()->instance(Kernel::class, new readonly class($renderData, $page, $site, $language, $layout, $theme) implements Kernel
    {
        public function __construct(
            private PublicPageRenderData $renderData,
            private Page $page,
            private Site $site,
            private Language $language,
            private Layout $layout,
            private Theme $theme,
        ) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            $state = resolve(FrontendContextReader::class);
            expect($state)->toBeInstanceOf(FrontendState::class);
            $state->withPage($this->page)->withSite($this->site)->withLanguage($this->language)->withLayout($this->layout)->withTheme($this->theme);
            $state->setFrontendData('publicPageRenderData', $this->renderData);

            return new Response('<html>Rendered models</html>', Response::HTTP_OK);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/rendered-models-static-test']);
    $pageUrl = PageUrl::query()->where('url', '/rendered-models-static-test')->firstOrFail();
    $fingerprintFrom = fn (StaticPageArtifactSourceData $source): string => BuildStaticPageArtifactMetadataAction::run(
        $pageUrl,
        $renderData,
        $source,
        new Response(''),
    )->dependencies['fingerprint'];

    expect($manifest['artifacts'][0]['dependencies']['fingerprint'])
        ->toBe($fingerprintFrom(StaticPageArtifactSourceData::fromModels($page, $site, $language, $layout, $theme)))
        ->not->toBe($fingerprintFrom(StaticPageArtifactSourceData::fromModels($page, $site, $language, null, $theme)));
});

it('generates static html artifacts for the default enabled site domain', function (): void {
    config()->set('cache.default', 'array');

    [, $site, $renderData, $language] = staticPageArtifactsRenderData('/default-domain-static-test');

    SiteDomain::factory()
        ->state([
            'site_id' => $site->id,
            'language_id' => $language->id,
            'scheme' => 'https',
            'domain' => 'preview.example.test',
            'path' => '/',
            'default' => false,
        ])
        ->createOne();

    app()->instance(Kernel::class, new readonly class($renderData) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);

            return new Response('<html>Default domain</html>', Response::HTTP_OK, ['surrogate-key' => $this->renderData->surrogateKeys[0]]);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/default-domain-static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($manifest['artifacts'])->toHaveCount(1)
        ->and($manifest['artifacts'][0]['file'])->toBe('https.example.test/default-domain-static-test/index.html')
        ->and(File::exists($store->root() . '/https.preview.example.test/default-domain-static-test/index.html'))->toBeFalse();
});

it('inspects response bodies before writing static artifacts', function (): void {
    config()->set('cache.default', 'array');

    [, $site, $renderData] = staticPageArtifactsRenderData('/unguarded-unsafe-static-test');

    app()->instance(Kernel::class, new readonly class($renderData) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);

            return new Response('<html><body data-model-id="42">Unsafe</body></html>');
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/unguarded-unsafe-static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($manifest['artifacts'])->toBe([])
        ->and(File::exists($store->root() . '/https.example.test/unguarded-unsafe-static-test/index.html'))->toBeFalse()
        ->and($store->readManifest()['artifacts'])->toBe([]);
});

it('rejects signed admin urls before writing static artifacts', function (): void {
    config()->set('cache.default', 'array');

    [, $site, $renderData] = staticPageArtifactsRenderData('/signed-admin-url-static-test');

    app()->instance(Kernel::class, new readonly class($renderData) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);

            return new Response('<html><body><a href="/admin/pages/1/edit?signature=plain-signature">Edit</a></body></html>');
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/signed-admin-url-static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($manifest['artifacts'])->toBe([])
        ->and(File::exists($store->root() . '/https.example.test/signed-admin-url-static-test/index.html'))->toBeFalse();
});

it('trusts html already inspected by the frontend renderer before writing static artifacts', function (): void {
    config()->set('cache.default', 'array');

    [, $site, $renderData] = staticPageArtifactsRenderData('/already-inspected-static-test');

    app()->instance(Kernel::class, new readonly class($renderData) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            $html = '<html><body>Already inspected</body></html>';

            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);
            resolve(FrontendContextReader::class)->setFrontendData('publicHtmlSafetyInspected', true);
            resolve(FrontendContextReader::class)->setFrontendData('publicHtmlSafetyInspectedHash', hash('xxh128', $html));

            return new Response($html);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/already-inspected-static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($manifest['artifacts'])->toHaveCount(1)
        ->and(File::get($store->root() . '/https.example.test/already-inspected-static-test/index.html'))->toBe('<html><body>Already inspected</body></html>');
});

it('does not write baked CSRF markers even when the frontend renderer marked the response inspected', function (string $html): void {
    config()->set('cache.default', 'array');

    [, $site, $renderData] = staticPageArtifactsRenderData('/baked-csrf-static-test');

    app()->instance(Kernel::class, new readonly class($renderData, $html) implements Kernel
    {
        public function __construct(
            private PublicPageRenderData $renderData,
            private string $html,
        ) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);
            resolve(FrontendContextReader::class)->setFrontendData('publicHtmlSafetyInspected', true);
            resolve(FrontendContextReader::class)->setFrontendData('publicHtmlSafetyInspectedHash', hash('xxh128', $this->html));

            return new Response($this->html);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/baked-csrf-static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($manifest['artifacts'])->toBe([])
        ->and(File::exists($store->root() . '/https.example.test/baked-csrf-static-test/index.html'))->toBeFalse();
})->with([
    'csrf input' => '<html><body><form><input name="_token" value="abc123"></form></body></html>',
    'Livewire script configuration' => '<html><body><script>window.livewireScriptConfig = {"csrf":"abc123","uri":"/livewire/update"};</script></body></html>',
]);

it('re-inspects static html when inspected content changes after rendering', function (): void {
    config()->set('cache.default', 'array');

    [, $site, $renderData] = staticPageArtifactsRenderData('/mutated-after-inspection-static-test');

    app()->instance(Kernel::class, new readonly class($renderData) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);
            resolve(FrontendContextReader::class)->setFrontendData('publicHtmlSafetyInspected', true);
            resolve(FrontendContextReader::class)->setFrontendData('publicHtmlSafetyInspectedHash', hash('xxh128', '<html><body>Safe</body></html>'));

            return new Response('<html><body data-model-id="42">Mutated</body></html>');
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/mutated-after-inspection-static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($manifest['artifacts'])->toBe([])
        ->and(File::exists($store->root() . '/https.example.test/mutated-after-inspection-static-test/index.html'))->toBeFalse();
});

it('builds public render data when the frontend renderer does not expose it', function (): void {
    config()->set('cache.default', 'array');

    [$page, $site] = staticPageArtifactsRenderData('/fallback-render-data-static-test');

    app()->instance(Kernel::class, new class implements Kernel
    {
        public function bootstrap(): void {}

        public function handle($request): Response
        {
            return new Response('<html><body>Fallback render data</body></html>');
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/fallback-render-data-static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($manifest['artifacts'])->toHaveCount(1)
        ->and($manifest['artifacts'][0]['dependencies'])->toHaveKey('fingerprint')
        ->and(json_encode($manifest, JSON_THROW_ON_ERROR))->not->toContain('"id":' . $page->id)
        ->and(File::get($store->root() . '/https.example.test/fallback-render-data-static-test/index.html'))
        ->toBe('<html><body>Fallback render data</body></html>');
});

it('skips urls without an enabled site domain or writable html response', function (): void {
    config()->set('cache.default', 'array');

    [, $siteWithoutDomain] = staticPageArtifactsRenderData('/missing-domain-static-test');
    SiteDomain::query()->where('site_id', $siteWithoutDomain->id)->delete();

    [, $siteWithJson, $renderData] = staticPageArtifactsRenderData('/json-static-test', 'json.example.test');

    app()->instance(Kernel::class, new readonly class($renderData) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData) {}

        public function bootstrap(): void {}

        public function handle($request): IlluminateResponse
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);

            return new IlluminateResponse('{"ok":true}', Response::HTTP_OK, ['content-type' => 'application/json']);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $missingDomainManifest = GenerateStaticPageArtifactsAction::run(siteId: $siteWithoutDomain->id, urls: ['/missing-domain-static-test']);
    $jsonManifest = GenerateStaticPageArtifactsAction::run(siteId: $siteWithJson->id, urls: ['/json-static-test']);
    $store = resolve(StaticPageArtifactStore::class);

    expect($missingDomainManifest['artifacts'])->toBe([])
        ->and($jsonManifest['artifacts'])->toBe([])
        ->and(File::exists($store->root() . '/https.example.test/missing-domain-static-test/index.html'))->toBeFalse()
        ->and(File::exists($store->root() . '/https.example.test/json-static-test/index.html'))->toBeFalse();
});

it('generates static HTML from hydrated contributor data without public-view queries or internals', function (): void {
    config()->set('cache.default', 'array');
    [$seedPage, $site, $seedRenderData, $seedLanguage] = staticPageArtifactsRenderData('/catalogue-static-test');

    resolve(PublicRenderDataContributorRegistry::class)->register(new class implements PublicRenderDataContributor
    {
        public function key(): string
        {
            return 'fixture.catalogue';
        }

        public function supports(FrontendRenderContextData $context): bool
        {
            return true;
        }

        public function metadata(FrontendRenderContextData $context): PublicRenderDataContributionMetadataData
        {
            return new PublicRenderDataContributionMetadataData('catalogue-v1');
        }

        public function contribute(FrontendRenderContextData $context): PublicRenderDataContributionData
        {
            return new PublicRenderDataContributionData((object) [
                'products' => [(object) ['name' => 'Tea', 'price' => '4.00']],
            ]);
        }

        public function cacheDependencyModelTypes(): array
        {
            return [];
        }
    });

    $renderData = BuildPublicPageRenderDataAction::run(new FrontendRenderContextData(
        page: $seedPage,
        site: $site,
        language: $seedLanguage,
        layout: Layout::query()->find($seedPage->layout_id),
        theme: $site->theme,
        runtimeManifest: $seedRenderData->runtimeManifest,
    ));
    $counter = new stdClass;
    $counter->queries = 0;
    $counter->duringRender = null;

    app()->instance(Kernel::class, new readonly class($renderData, $counter) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData, private stdClass $counter) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);
            DB::listen(function (): void {
                $this->counter->queries++;
            });
            $html = Blade::render('<article>{{ $renderData->extensionData(\'fixture.catalogue\')->products[0]->name }}</article>', ['renderData' => $this->renderData]);
            $this->counter->duringRender = $this->counter->queries;

            return new Response($html, Response::HTTP_OK, ['content-type' => 'text/html']);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/catalogue-static-test']);
    $html = File::get(resolve(StaticPageArtifactStore::class)->root() . '/https.example.test/catalogue-static-test/index.html');

    expect($manifest['artifacts'])->toHaveCount(1)
        ->and($html)->toContain('<article>Tea</article>')
        ->and($counter->duringRender)->toBe(0);

    foreach (['admin', 'permission', 'package', 'Capell\\', 'field_path', 'signed'] as $forbidden) {
        expect($html)->not->toContain($forbidden);
    }
});

/**
 * @return array{0: Page, 1: Site, 2: PublicPageRenderData}
 */
/**
 * A kernel that renders the page's static HTML and runs $during while it renders.
 */
function staticExportKernel(PublicPageRenderData $renderData, ?Closure $during = null): Kernel
{
    return new readonly class($renderData, $during) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData, private ?Closure $during) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);
            ($this->during)?->__invoke();

            return new Response('<html>Static</html>', Response::HTTP_OK);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    };
}

function staticExportReadEligibility(?CarbonImmutable $transition = null): void
{
    resolve(PublicPageReadEligibilityRegistry::class)->register(new readonly class($transition) implements PublicPageReadEligibility, SchedulesPublicReadTransitions
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public function __construct(private ?CarbonImmutable $transition) {}

        public function key(): string
        {
            return 'static-export-test';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return true;
        }

        public function nextPublicReadTransitionAfter(CarbonImmutable $now, ?int $siteId = null): ?CarbonImmutable
        {
            return $this->transition instanceof CarbonImmutable && $now->lessThan($this->transition) ? $this->transition : null;
        }
    });
}

it('refuses an export write when the public-read rules change after its render', function (): void {
    [, $site, $renderData] = staticPageArtifactsRenderData('/static-race');
    staticExportReadEligibility();
    app()->instance(Kernel::class, staticExportKernel($renderData, static function () use ($site): void {
        // The rules change while the page is being rendered.
        RecordPublicReadEligibilityChangeAction::run('test', $site->id);
    }));

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/static-race']);

    expect($manifest['artifacts'])->toBe([])
        ->and($manifest['withheld'])->toBe(['/static-race'])
        ->and(File::exists(resolve(StaticPageArtifactStore::class)->root() . '/https.example.test/static-race/index.html'))->toBeFalse();
});

it('writes no static export of a page under time-bounded public-read rules', function (): void {
    [, $site, $renderData] = staticPageArtifactsRenderData('/static-scheduled');
    staticExportReadEligibility(CarbonImmutable::now()->addHour());
    app()->instance(Kernel::class, staticExportKernel($renderData));

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/static-scheduled']);

    expect($manifest['artifacts'])->toBe([])
        ->and($manifest['withheld'])->toBe(['/static-scheduled'])
        ->and(File::exists(resolve(StaticPageArtifactStore::class)->root() . '/https.example.test/static-scheduled/index.html'))->toBeFalse();
});

it('exports a page whose public-read rules are unchanged and open-ended', function (): void {
    [, $site, $renderData] = staticPageArtifactsRenderData('/static-open');
    staticExportReadEligibility();
    app()->instance(Kernel::class, staticExportKernel($renderData));

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/static-open']);

    expect($manifest['artifacts'])->toHaveCount(1)
        ->and($manifest['withheld'])->toBe([])
        ->and(File::get(resolve(StaticPageArtifactStore::class)->root() . '/https.example.test/static-open/index.html'))->toBe('<html>Static</html>');
});

it('exports while no leased cache lock can be taken, fenced by the store lock a withdrawal holds', function (): void {
    [, $site, $renderData] = staticPageArtifactsRenderData('/static-fenced');
    staticExportReadEligibility();
    $store = resolve(StaticPageArtifactStore::class);
    $withdrawalCouldStart = null;
    app()->instance(Kernel::class, staticExportKernel($renderData));
    // No cache lock is ever available: an export must not depend on a lease.
    Cache::extend('no-locks', fn (): Repository => Cache::repository(new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null): ArrayLock
        {
            return new class($this, $name, $seconds, $owner) extends ArrayLock
            {
                public function acquire(): bool
                {
                    return false;
                }
            };
        }
    }));
    config(['cache.stores.no-locks' => ['driver' => 'no-locks'], 'cache.default' => 'no-locks']);
    Cache::forgetDriver('no-locks');
    File::partialMock()->shouldReceive('move')->andReturnUsing(static function (string $from, string $to) use ($store, &$withdrawalCouldStart): bool {
        $moved = rename($from, $to);

        // The moment the exported page lands.
        if (str_ends_with($to, '/static-fenced/index.html')) {
            $probe = fopen($store->ownershipPath() . '.lock', 'c+');
            $withdrawalCouldStart = flock($probe, LOCK_EX | LOCK_NB);
            flock($probe, LOCK_UN);
            fclose($probe);
        }

        return $moved;
    });

    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/static-fenced']);

    expect($manifest['withheld'])->toBe([])
        ->and($manifest['artifacts'])->toHaveCount(1)
        // While the bytes land, a withdrawal of this store would have to wait.
        ->and($withdrawalCouldStart)->toBeFalse();
});

it('bounds static exports only by schedules that can affect their own site', function (): void {
    [, $embargoed, $embargoedRender] = staticPageArtifactsRenderData('/embargoed', 'embargoed.example.test');
    [, $open, $openRender] = staticPageArtifactsRenderData('/open', 'open.example.test');
    resolve(PublicPageReadEligibilityRegistry::class)->register(new readonly class($embargoed->id) implements PublicPageReadEligibility, SchedulesPublicReadTransitions
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public function __construct(private int $embargoedSite) {}

        public function key(): string
        {
            return 'static-export-site-embargo';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return true;
        }

        public function nextPublicReadTransitionAfter(CarbonImmutable $now, ?int $siteId = null): ?CarbonImmutable
        {
            // An embargo that lifts in an hour, on one site only.
            return $siteId === null || $siteId === $this->embargoedSite ? $now->addHour() : null;
        }
    });

    app()->instance(Kernel::class, staticExportKernel($openRender));
    $openManifest = GenerateStaticPageArtifactsAction::run(siteId: $open->id, urls: ['/open']);
    app()->instance(Kernel::class, staticExportKernel($embargoedRender));
    $embargoedManifest = GenerateStaticPageArtifactsAction::run(siteId: $embargoed->id, urls: ['/embargoed']);

    expect($openManifest['withheld'])->toBe([])
        ->and($openManifest['artifacts'])->toHaveCount(1)
        ->and($embargoedManifest['withheld'])->toBe(['/embargoed'])
        ->and($embargoedManifest['artifacts'])->toBe([]);
});

function staticPageArtifactsRenderData(string $url, string $domain = 'example.test'): array
{
    $page = Page::factory()
        ->withTranslations()
        ->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    SiteDomain::query()
        ->where('site_id', $site->id)
        ->where('language_id', $language->id)
        ->delete();
    SiteDomain::factory()
        ->state([
            'site_id' => $site->id,
            'language_id' => $language->id,
            'scheme' => 'https',
            'domain' => $domain,
            'path' => '/',
            'default' => true,
        ])
        ->createOne();
    PageUrl::factory()
        ->page($page)
        ->site($site)
        ->language($language)
        ->state(['url' => $url])
        ->createOne();
    $runtime = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $renderData = new PublicPageRenderData(
        layoutGraph: null,
        runtimeManifest: $runtime,
        resourcePlan: new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty')),
        surrogateKeys: ['page-' . $page->id],
    );

    return [$page, $site, $renderData, $language];
}

it('invalidates a static artifact when its agent term dependency changes without a render cache entry', function (): void {
    [, $site, $renderData] = staticPageArtifactsRenderData('/agent-static-dependency');
    $term = Term::factory()->create();
    $renderData->extensionCacheDependencies = [PublicRenderDataCacheDependencyData::forModel($term)];
    app()->instance(Kernel::class, new readonly class($renderData) implements Kernel
    {
        public function __construct(private PublicPageRenderData $renderData) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            resolve(FrontendContextReader::class)->setFrontendData('publicPageRenderData', $this->renderData);

            return new Response('<html>Public term</html>', Response::HTTP_OK);
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    });
    $manifest = GenerateStaticPageArtifactsAction::run(siteId: $site->id, urls: ['/agent-static-dependency']);
    $file = resolve(StaticPageArtifactStore::class)->root() . '/' . $manifest['artifacts'][0]['file'];
    expect(File::exists($file))->toBeTrue();

    $term->update(['name' => 'Changed term']);

    expect(File::exists($file))->toBeFalse();
});
