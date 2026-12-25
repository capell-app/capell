<?php

declare(strict_types=1);

namespace Capell\Core\Support\Renderables;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Manifest\ExtensionContributionData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Facades\CapellCore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Says whether the kind of a page can be shown. A page that is shown by a
 * component of an extension cannot, while the extension is off or gone: it
 * answers 404 and no list names it. Nothing is changed in the page, so it is
 * back when the extension is.
 *
 * Queries ask through Blueprint::accessible() or Blueprint::showable().
 */
final class PageKinds
{
    private const int SECONDS_BETWEEN_LOG_LINES = 86400;

    private const string LOGGED_PREFIX = 'capell:page-kind-missing:';

    public function __construct(private readonly RenderableRegistry $renderables) {}

    /** @return list<string> the page components that can be shown now */
    public function showable(): array
    {
        return array_map(strval(...), array_keys($this->renderables->allForType(RenderableTypeEnum::Page)));
    }

    /**
     * The component this page needs and that is not there, or null when the page can be shown.
     *
     * @template TPage of Model
     *
     * @param  Pageable<TPage>  $page
     */
    public function missingComponent(Pageable $page): ?string
    {
        $blueprint = $page->blueprint;
        $strategy = $this->firstSet(data_get($page->meta, 'rendering_strategy'), data_get($blueprint, 'meta.rendering_strategy'));
        $isShownByComponent = $blueprint?->is_livewire === true || $strategy === RenderingStrategyEnum::FullLivewire->value;

        if (! $isShownByComponent) {
            return null;
        }

        $component = $this->firstSet(data_get($page->meta, 'component'), data_get($blueprint, 'component'), data_get($blueprint, 'meta.component'));

        return is_string($component) && $component !== '' && ! in_array(trim($component), $this->showable(), true)
            ? trim($component)
            : null;
    }

    /** The name of the extension a component belongs to, as an owner knows it, or null when nothing here says so. */
    public function extensionOf(string $component): ?string
    {
        $contribution = 'renderable:' . RenderableTypeEnum::Page->value . ':' . $component;

        // An extension that is off is still on the disk and says what it brings.
        $package = CapellCore::getPackages()->first(static fn (PackageData $package): bool => array_any(
            $package->getContributions(),
            static fn (ExtensionContributionData $contributed): bool => $contributed->key === $contribution,
        ));

        if ($package instanceof PackageData) {
            return $package->getLabel();
        }

        // One that is gone left only its prefix, such as capell-blog::page.blog.
        return str_contains($component, '::') ? Str::headline(Str::after(Str::before($component, '::'), 'capell-')) : null;
    }

    /** One line a day for each component, however many visitors ask for the page. */
    public function logMissing(string $component): void
    {
        try {
            if (! Cache::add(self::LOGGED_PREFIX . hash('xxh128', $component), true, self::SECONDS_BETWEEN_LOG_LINES)) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        Log::warning('Pages of this kind answer "not found", because the extension that shows them is off or not installed.', [
            'extension' => $this->extensionOf($component) ?? 'unknown',
            'component' => $component,
        ]);
    }

    /** A setting left empty on the page falls back to its type, as when the page is drawn. */
    private function firstSet(mixed ...$values): mixed
    {
        return array_find($values, static fn (mixed $value): bool => $value !== null);
    }
}
