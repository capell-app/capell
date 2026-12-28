<?php

declare(strict_types=1);

use Capell\Core\Actions\Security\ResolveCspHashSourcesAction;
use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\FrontendResourceKind;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Language;
use Capell\Core\Support\Security\CspHashSource;
use Capell\Frontend\Actions\CollectFrontendResourceContributionsAction;
use Capell\Frontend\Actions\ResolveFrontendResourcePlanAction;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\File;

function staleSnapshotReloadContext(RenderingStrategyEnum $strategy, ?Language $language = null): FrontendResourceContextData
{
    return new FrontendResourceContextData(null, null, $language, null, null, FrontendRuntimeManifestData::forRenderingStrategy($strategy));
}

function staleSnapshotReloadResources(RenderingStrategyEnum $strategy, ?Language $language = null): array
{
    return collect(CollectFrontendResourceContributionsAction::run(staleSnapshotReloadContext($strategy, $language)))
        ->map(fn (FrontendResourceContributionData $contribution) => $contribution->resource)
        ->filter(fn ($resource): bool => $resource->handle === 'capell-app/frontend:livewire-stale-snapshot-reload')
        ->values()
        ->all();
}

it('adds the stale snapshot reload script to every page that runs Livewire', function (): void {
    $resources = staleSnapshotReloadResources(RenderingStrategyEnum::BladeWithIslands);

    expect($resources)->toHaveCount(1)
        ->and($resources[0]->kind)->toBe(FrontendResourceKind::InlineScript)
        // What the script does in a page is run in tests/JavaScript/livewire-stale-snapshot-reload.test.mjs.
        ->and((string) $resources[0]->source->content)->toContain('possibly because it is out of date');
});

it('leaves pages without Livewire alone', function (): void {
    expect(staleSnapshotReloadResources(RenderingStrategyEnum::BladeOnly))->toBe([]);
});

it('offers the hash of the script each page language renders to hosts that build a hash-based CSP', function (?string $code): void {
    $published = lang_path('vendor/capell-frontend/de');
    File::ensureDirectoryExists($published);
    File::put($published . '/messages.php', "<?php return ['livewire_stale_snapshot_reload' => 'Diese Seite ist veraltet. Neu laden?'];");

    try {
        $language = $code === null ? null : (new Language)->forceFill(['code' => $code]);
        $context = staleSnapshotReloadContext(RenderingStrategyEnum::BladeWithIslands, $language);
        $plan = ResolveFrontendResourcePlanAction::run(CollectFrontendResourceContributionsAction::run($context));
        $rendered = resolve(FrontendResourcePlanRenderer::class)->render($plan, $context);
        $content = (string) staleSnapshotReloadResources(RenderingStrategyEnum::BladeWithIslands, $language)[0]->source->content;
        $hash = CspHashSource::forContent($content);

        expect($rendered->scriptHashSources)->toContain($hash)
            ->and(ResolveCspHashSourcesAction::run()->script)->toContain($hash)
            ->and($content)->toContain($code === 'de' ? 'Diese Seite ist veraltet' : 'possibly because it is out of date');
    } finally {
        File::deleteDirectory($published);
    }
})->with([
    'no page language' => [null],
    'English' => ['en'],
    'a locale without its own translation' => ['en-GB'],
    'a locale translated in a published override' => ['de'],
]);

it('asks in the language of the page', function (): void {
    resolve(Translator::class)->addLines(['messages.livewire_stale_snapshot_reload' => 'Diese Seite ist veraltet. <Neu laden?>'], 'de', 'capell-frontend');
    $language = (new Language)->forceFill(['code' => 'de']);

    $english = (string) staleSnapshotReloadResources(RenderingStrategyEnum::BladeWithIslands)[0]->source->content;
    $german = (string) staleSnapshotReloadResources(RenderingStrategyEnum::BladeWithIslands, $language)[0]->source->content;

    expect($english)->toContain('possibly because it is out of date')->not->toContain('__CAPELL_STALE_SNAPSHOT_RELOAD_MESSAGE__')
        ->and($german)->toContain('"Diese Seite ist veraltet. \\u003CNeu laden?\\u003E"')->not->toContain('out of date');
});
