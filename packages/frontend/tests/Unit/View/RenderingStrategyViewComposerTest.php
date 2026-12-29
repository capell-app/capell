<?php

declare(strict_types=1);

use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Http\View\RenderingStrategyViewComposer;
use Capell\Frontend\Tests\Fixtures\HasFrontendRenderData;
use Illuminate\View\View;

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function composedRenderingStrategyData(array $data = []): array
{
    $view = view()->file(dirname(__DIR__, 3) . '/resources/views/app.blade.php', $data);
    assert($view instanceof View);

    resolve(RenderingStrategyViewComposer::class)->compose($view);

    return $view->getData();
}

it('leaves existing runtime manifests untouched during public view composition', function (): void {
    $manifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);

    $data = composedRenderingStrategyData(['runtimeManifest' => $manifest]);

    expect($data)->toBe(['runtimeManifest' => $manifest]);
});

it('adds a livewire runtime manifest from the active frontend page strategy', function (): void {
    $page = Page::factory()->make([
        'meta' => ['rendering_strategy' => RenderingStrategyEnum::FullLivewire->value],
    ]);

    app()->instance(FrontendContextReader::class, new class($page) implements FrontendContextReader
    {
        use HasFrontendRenderData;

        public function __construct(private readonly Pageable $page) {}

        public function site(): ?Site
        {
            return null;
        }

        public function language(): ?Language
        {
            return null;
        }

        public function page(): Pageable
        {
            return $this->page;
        }

        public function layout(): ?Layout
        {
            return null;
        }

        public function theme(): ?Theme
        {
            return null;
        }

        public function params(): array
        {
            return [];
        }

        public function slug(): ?string
        {
            return null;
        }

        public function isError(): bool
        {
            return false;
        }
    });

    $data = composedRenderingStrategyData();

    expect($data['runtimeManifest']->renderingStrategy)->toBe(RenderingStrategyEnum::FullLivewire)
        ->and($data['runtimeManifest']->usesLivewire)->toBeTrue()
        ->and($data['livewireEnabled'])->toBeTrue();
});

it('falls back to blade only view data when frontend context cannot resolve a page', function (): void {
    app()->instance(FrontendContextReader::class, new class implements FrontendContextReader
    {
        use HasFrontendRenderData;

        public function site(): ?Site
        {
            return null;
        }

        public function language(): ?Language
        {
            return null;
        }

        public function page(): ?Pageable
        {
            throw new RuntimeException('No frontend page has been resolved.');
        }

        public function layout(): ?Layout
        {
            return null;
        }

        public function theme(): ?Theme
        {
            return null;
        }

        public function params(): array
        {
            return [];
        }

        public function slug(): ?string
        {
            return null;
        }

        public function isError(): bool
        {
            return false;
        }
    });

    $data = composedRenderingStrategyData();

    expect($data['runtimeManifest']->renderingStrategy)->toBe(RenderingStrategyEnum::BladeOnly)
        ->and($data['runtimeManifest']->usesLivewire)->toBeFalse()
        ->and($data['livewireEnabled'])->toBeFalse();
});
