<?php

declare(strict_types=1);

use Capell\Core\Actions\SetSiteBrandingAction;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Data\SiteBrandingData;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Assets\ThemeTokenStore;
use Capell\Core\ThemeStudio\Contracts\ThemeRuntimeSettings;
use Capell\Core\ThemeStudio\Data\BrandProfileData;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Frontend\Actions\BuildPublicHeadDataAction;
use Capell\Frontend\Actions\GetThemeColorsAction;
use Capell\Frontend\Actions\RegenerateSiteErrorPagesAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\StaticErrorPageStore;
use Capell\Frontend\Data\ColorData;
use Capell\Frontend\Data\FrontendContext;
use Capell\Frontend\Support\Error\ErrorPageFallbackManifestStore;
use Capell\Frontend\Support\Error\ErrorPageManifestStore;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Support\Themes\ThemeTokenHeadCloseHook;
use Capell\Frontend\Tests\Support\RecordingStaticErrorPageStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 4) . '/tests/Support/FrontendViewFixture.php';

it('changes one site palette without changing its installed theme or another site', function (): void {
    $theme = Theme::factory()->createOne(['meta' => ['colors' => ['primary' => '#111827', 'secondary' => '#334155']]]);
    $site = Site::factory()->createOne(['theme_id' => $theme->id, 'meta' => ['site_spec_hash' => 'original-plan']]);
    $sibling = Site::factory()->createOne(['theme_id' => $theme->id]);
    $themeMeta = $theme->meta;

    SetSiteBrandingAction::run($site, new SiteBrandingData(primary: '#123456', accent: '#654321'));
    $site->refresh();

    $palette = GetThemeColorsAction::run($theme, $site)->mapWithKeys(fn (ColorData $color): array => [$color->name => $color->color])->all();

    expect($site->getThemeColor('primary'))->toBe('#123456')
        ->and($site->getThemeColor('secondary'))->toBe('#334155')
        ->and($palette['primary'])->toBe('#123456')
        ->and($palette['accent'])->toBe('#654321')
        ->and($sibling->fresh()->getThemeColor('primary'))->toBe('#111827')
        ->and($site->theme_id)->toBe($theme->id)
        ->and($site->meta['site_spec_hash'])->toBe('original-plan')
        ->and($theme->fresh()->meta)->toEqual($themeMeta);

    SetSiteBrandingAction::run($site, new SiteBrandingData);

    expect($site->fresh()->getThemeColor('primary'))->toBe('#111827')
        ->and($site->fresh()->meta)->not->toHaveKey('branding');
});

it('uses the newly selected theme after the previous relation was loaded', function (): void {
    $first = Theme::factory()->createOne(['meta' => ['colors' => ['primary' => '#111827']]]);
    $second = Theme::factory()->createOne(['meta' => ['colors' => ['primary' => '#334155']]]);
    $site = Site::factory()->createOne(['theme_id' => $first->id]);
    SetSiteBrandingAction::run($site, new SiteBrandingData(primary: '#123456'));
    expect($site->getThemeColor('primary'))->toBe('#123456');

    $site->theme_id = $second->id;
    $site->save();

    expect($site->getThemeColor('primary'))->toBe('#334155');
    SetSiteBrandingAction::run($site, new SiteBrandingData(primary: '#654321'));
    expect($site->fresh()->getThemeColor('primary'))->toBe('#654321');
});

it('hydrates the public head palette from the served site without querying or exposing its metadata', function (): void {
    frontendViewFixture();
    $state = resolve(FrontendState::class);
    $theme = $state->theme() ?? throw new RuntimeException('Expected the fixture theme.');
    $site = $state->site() ?? throw new RuntimeException('Expected the fixture site.');
    $theme->key = 'public-brand-test';
    $theme->meta = ['colors' => ['primary' => '#111827']];

    $site->meta = ['branding' => ['theme_key' => $theme->key, 'colors' => ['primary' => '#123456', 'secondary' => '#654321']]];
    resolve(ThemeRuntimeSettings::class)->activePreset();

    DB::connection()->enableQueryLog();
    try {
        $head = BuildPublicHeadDataAction::run(livewireEnabled: false);
        $html = view('capell::public.head', ['renderData' => $head])->render();
        expect($html)->toContain('--color-primary:rgb(18, 52, 86);')
            ->and($html)->toContain('--color-secondary:rgb(101, 67, 33);')
            ->and($html)->not->toContain('branding')
            ->and($html)->not->toContain('theme_key')
            ->and(DB::connection()->getQueryLog())->toBe([]);
    } finally {
        DB::connection()->disableQueryLog();
    }
});

it('rebuilds existing static error pages when site branding changes or is cleared', function (): void {
    $store = new RecordingStaticErrorPageStore;
    app()->instance(StaticErrorPageStore::class, $store);
    $renderer = Mockery::mock(ThemePreviewRendererInterface::class);
    $renderer->shouldReceive('render')->andReturnUsing(fn (Theme $theme, Site $site, Page $page): Response => new Response('<style>:root { --color-primary:' . $site->getThemeColor('primary') . '; }</style>'));
    app()->instance(ThemePreviewRendererInterface::class, $renderer);
    $theme = Theme::factory()->createOne(['meta' => ['colors' => ['primary' => '#111827']]]);
    $site = Site::factory()->createOne(['theme_id' => $theme->id]);
    SiteDomain::factory()->for($site)->createOne();

    try {
        RegenerateSiteErrorPagesAction::run($site->id);
        expect(implode('', $store->files))->toContain('--color-primary:#111827;');

        SetSiteBrandingAction::run($site, new SiteBrandingData(primary: '#123456'));
        RegenerateSiteErrorPagesAction::run($site->id, force: false);
        expect(implode('', $store->files))->toContain('--color-primary:#123456;')
            ->and(implode('', $store->files))->not->toContain('--color-primary:#111827;');

        SetSiteBrandingAction::run($site, new SiteBrandingData);
        RegenerateSiteErrorPagesAction::run($site->id, force: false);
        expect(implode('', $store->files))->toContain('--color-primary:#111827;')
            ->and(implode('', $store->files))->not->toContain('--color-primary:#123456;');
    } finally {
        File::delete(resolve(ErrorPageManifestStore::class)->path());
        File::delete(resolve(ErrorPageFallbackManifestStore::class)->path());
    }
});

it('reads valid stored site colours while ignoring malformed values and unrelated theme overrides', function (): void {
    $theme = Theme::factory()->make(['key' => 'installed', 'meta' => ['colors' => ['primary' => '#111827', 'accent' => '#334155']]]);
    $site = Site::factory()->make(['meta' => ['branding' => [
        'theme_key' => 'installed',
        'colors' => ['primary' => '#123456', 'accent' => '</style><script>alert(1)</script>', 'secondary' => ['bad']],
    ]]]);
    $site->setRelation('theme', $theme);

    expect($site->getThemeColor('primary'))->toBe('#123456')
        ->and($site->getThemeColor('accent'))->toBe('#334155');

    $site->setRelation('theme', Theme::factory()->make(['key' => 'different', 'meta' => ['colors' => ['primary' => '#654321']]]));

    expect($site->getThemeColor('primary'))->toBe('#654321');
});

it('rejects unsafe site branding before it can be persisted', function (string $value): void {
    $site = Site::factory()->createOne();
    $before = $site->meta;

    expect(fn (): mixed => SetSiteBrandingAction::run($site, new SiteBrandingData(primary: $value)))
        ->toThrow(InvalidArgumentException::class);

    expect($site->fresh()->meta)->toBe($before);
})->with(['red; color: blue', '</style><script>alert(1)</script>', 'url(https://example.test)', '#12345']);

it('invalidates site public output when branding is changed or cleared', function (): void {
    $site = Site::factory()->createOne();
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    SetSiteBrandingAction::run($site, new SiteBrandingData(primary: '#123456'));
    Event::assertDispatched(FrontendSurrogateKeysInvalidated::class, fn (FrontendSurrogateKeysInvalidated $event): bool => in_array('site-' . $site->id, $event->surrogateKeys, true));

    Event::fake([FrontendSurrogateKeysInvalidated::class]);
    SetSiteBrandingAction::run($site, new SiteBrandingData);
    Event::assertDispatched(FrontendSurrogateKeysInvalidated::class, fn (FrontendSurrogateKeysInvalidated $event): bool => in_array('site-' . $site->id, $event->surrogateKeys, true));
});

it('renders site tokens after shared tokens without leaking branding or contaminating another site', function (): void {
    $theme = Theme::factory()->make(['key' => 'site-brand-test', 'meta' => ['editor' => ['tokens' => ['primaryColor' => '#111827']]]]);
    $site = Site::factory()->make(['meta' => ['branding' => ['theme_key' => $theme->key, 'colors' => ['primary' => '#123456']]]]);
    $sibling = Site::factory()->make(['meta' => []]);
    $directory = storage_path('app/testing/site-brand-' . bin2hex(random_bytes(4)));
    $store = new ThemeTokenStore($directory);
    app()->instance(ThemeTokenStore::class, $store);

    $settings = Mockery::mock(ThemeRuntimeSettings::class);
    $settings->shouldReceive('activeTheme')->andReturn($theme->key);
    $settings->shouldReceive('activePreset')->andReturn('default');
    $settings->shouldReceive('brandProfile')->andReturn(new BrandProfileData);
    $settings->shouldReceive('themeOverrides')->andReturn([$theme->key => ['primaryColor' => '#334155']]);
    app()->instance(ThemeRuntimeSettings::class, $settings);

    $reader = new FrontendContext(site: $site, language: null, page: null, layout: null, theme: $theme, params: [], slug: null);
    app()->instance(FrontendContextReader::class, $reader);

    $registry = resolve(ThemeRegistry::class);
    $registry->register(new ThemeDefinitionData(
        key: $theme->key,
        name: 'Site brand test',
        description: '',
        package: 'capell-app/site-brand-test',
        previewImage: '',
        tags: [],
        bestFit: [],
        presets: [new ThemePresetData(key: 'default', name: 'Default', description: '', previewImage: '', values: ['primaryColor' => '#475569'])],
    ));
    $hook = resolve(ThemeTokenHeadCloseHook::class);

    try {
        $html = $hook->render(new RenderHookContext('head.close', null));
        $reader->site = $sibling;
        $siblingHtml = $hook->render(new RenderHookContext('head.close', null));
        $files = File::files($directory);

        expect($html)->toContain('--theme-primary: #123456;')
            ->and($html)->not->toContain('theme_key')
            ->and($html)->not->toContain('branding')
            ->and($html)->not->toContain('site_spec_hash')
            ->and($siblingHtml)->toContain('--theme-primary: #111827;')
            ->and($siblingHtml)->not->toContain('#123456')
            ->and($files)->toHaveCount(2)
            ->and($theme->key)->toBe('site-brand-test');
    } finally {
        File::deleteDirectory($directory);
    }
});
