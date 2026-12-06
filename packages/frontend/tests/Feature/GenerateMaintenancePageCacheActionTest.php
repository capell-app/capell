<?php

declare(strict_types=1);

use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Language;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Frontend\Actions\GenerateMaintenancePageCacheAction;
use Capell\Frontend\Actions\RenderPlainMaintenancePageAction;
use Capell\Frontend\Contracts\StaticMaintenancePageStore;
use Capell\Frontend\Exceptions\PublicRenderContractViolationException;
use Capell\Frontend\Support\Maintenance\MaintenanceManifestStore;
use Capell\Frontend\Tests\Support\FencesTestArtefactStore;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    File::delete(resolve(MaintenanceManifestStore::class)->path());

    $this->store = new class implements StaticMaintenancePageStore
    {
        use FencesTestArtefactStore;

        /** @var array<string, string> */
        public array $files = [];

        public function exists(string $file): bool
        {
            return array_key_exists($file, $this->files);
        }

        public function path(string $file): ?string
        {
            return $this->exists($file) ? storage_path('framework/testing/' . str_replace('/', '-', $file)) : null;
        }

        public function put(PublicArtefactPermit $permit, string $file, string $contents): void
        {
            $this->files[$file] = $contents;
        }
    };

    app()->instance(StaticMaintenancePageStore::class, $this->store);

    // The page is plain on purpose: the site's theme must not be involved at all.
    $renderer = Mockery::mock(ThemePreviewRendererInterface::class);
    $renderer->shouldNotReceive('render');

    app()->instance(ThemePreviewRendererInterface::class, $renderer);
});

afterEach(function (): void {
    File::delete(resolve(MaintenanceManifestStore::class)->path());
});

function maintenanceTestDomain(): SiteDomain
{
    $language = Language::factory()->english()->create();

    return SiteDomain::factory()->state([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => '/docs',
        'language_id' => $language->id,
    ])->create();
}

it('stores the maintenance page for each site domain and records it in the manifest', function (): void {
    $siteDomain = maintenanceTestDomain();

    GenerateMaintenancePageCacheAction::run($siteDomain->site);

    $expectedPath = 'maintenance/https.example.test/docs/' . $siteDomain->routing_identity . '/index.html';
    expect($this->store->files)->toHaveKey($expectedPath)
        ->and(data_get(resolve(MaintenanceManifestStore::class)->read(), 'sites.' . $siteDomain->site_id . '.domains.0.file'))
        ->toBe($expectedPath);
});

it('renders a plain page with the title and message editors set on the maintenance page', function (): void {
    $siteDomain = maintenanceTestDomain();
    resolve(PageCreator::class)->createMaintenancePage($siteDomain->site, $siteDomain->site->getAllLanguages())
        ->translations()->where('language_id', $siteDomain->language_id)->firstOrFail()
        ->update(['title' => 'Back at nine', 'content' => '<p>We are moving to a new warehouse.</p>']);

    GenerateMaintenancePageCacheAction::run($siteDomain->site);

    $html = collect($this->store->files)->first();
    expect($html)->toStartWith('<!DOCTYPE html>')
        ->toContain('<h1>Back at nine</h1>')
        ->toContain('<p>We are moving to a new warehouse.</p>')
        ->toMatch('/name="robots"\s+content="noindex"/')
        ->not->toContain('<img')
        ->not->toContain('<nav')
        ->not->toContain('<footer');
});

it('strips scripts and internal markers from the editor message before storing it', function (): void {
    $siteDomain = maintenanceTestDomain();
    resolve(PageCreator::class)->createMaintenancePage($siteDomain->site, $siteDomain->site->getAllLanguages())
        ->translations()->where('language_id', $siteDomain->language_id)->firstOrFail()
        ->update(['content' => '<p>Soon</p><script>alert(1)</script><!-- vendor/capell-app/admin -->']);

    GenerateMaintenancePageCacheAction::run($siteDomain->site);

    expect(collect($this->store->files)->first())
        ->toContain('<p>Soon</p>')
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('vendor/capell-app/admin');
});

it('rejects and does not store maintenance html that fails the public render contract', function (): void {
    $siteDomain = maintenanceTestDomain();
    RenderPlainMaintenancePageAction::shouldRun()->andReturn('<h1>Maintenance</h1><!-- vendor/capell-app/admin leaked here -->');

    expect(fn () => GenerateMaintenancePageCacheAction::run($siteDomain->site))
        ->toThrow(PublicRenderContractViolationException::class)
        ->and($this->store->files)->toBeEmpty();
});

it('falls back to the standard message when the maintenance page uses content blocks', function (): void {
    $siteDomain = maintenanceTestDomain();
    $translation = resolve(PageCreator::class)->createMaintenancePage($siteDomain->site, $siteDomain->site->getAllLanguages())
        ->translations()->where('language_id', $siteDomain->language_id)->firstOrFail();
    $translation->forceFill(['content' => [['type' => 'text', 'data' => ['content' => '<p>Blocks</p>']]]])->save();

    GenerateMaintenancePageCacheAction::run($siteDomain->site);

    expect(collect($this->store->files)->first())
        ->toContain(e(__('capell-frontend::errors.maintenance_description')));
});
