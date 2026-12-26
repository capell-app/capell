<?php

declare(strict_types=1);

namespace Capell\Frontend\Tests\Fixtures;

use Capell\Core\Contracts\Rendering\RenderHookExtensionInterface;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\PublicRenderDataContributor;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\PublicRenderDataCacheDependencyData;
use Capell\Frontend\Data\PublicRenderDataContributionData;
use Capell\Frontend\Data\PublicRenderDataContributionMetadataData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Events\FrontendContextResolved;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;

/**
 * Shows notices on every page of their site the way a page-builder package
 * shows its content: the records load as soon as the page is known, before its
 * render is built, and only plain words reach the render.
 */
final class PublicNoticeBoard implements PublicRenderDataContributor, RenderHookExtensionInterface
{
    /** How many times a render was built, rather than read from storage. */
    public int $builds = 0;

    /**
     * What to do once while a page is served: when the notices were `read`,
     * before the render is built, or while it is `built`, before it is stored.
     *
     * @var array<string, Closure>
     */
    public array $once = [];

    /** Leave unpublished notices out of the query, instead of dropping them once loaded. */
    public bool $queriesPublicOnly = false;

    /** Keep the loaded notices in the package's own cache, and declare them when they come from there. */
    public bool $keepsNotices = false;

    /** @var Collection<int, PublicNotice>|null */
    public ?Collection $kept = null;

    /** Declare the notices kept in the package's own cache while the render is built, rather than when they are read. */
    public bool $declaresWhileBuilding = false;

    /** @var list<PublicNotice> Notices the board depends on without loading them. */
    public array $dependsOn = [];

    /** @var (Closure(FrontendContextResolved): string)|null What to show of the page's own site and theme, before the notices. */
    public ?Closure $describes = null;

    /** @var list<string> */
    private array $words = [];

    public static function install(): self
    {
        PublicNotice::createTable();
        $board = new self;
        Event::listen(FrontendContextResolved::class, $board->load(...));
        app()->instance(self::class, $board);
        app()->tag(self::class, self::TAG);

        resolve(RenderHookRegistry::class)->registerExtension(RenderHookLocation::BodyEnd, $board);

        return $board;
    }

    public function load(FrontendContextResolved $resolved): void
    {
        $notices = PublicNotice::query()
            ->where('workspace_id', 0)
            ->where(static fn ($query) => $query->whereNull('site_id')->orWhere('site_id', $resolved->context->site?->getKey()));

        if ($this->queriesPublicOnly) {
            $notices->where('visible_from', '<=', now());
        }

        $shown = $this->kept;
        $this->declaresWhileBuilding || $shown?->each(resolve(RenderedModelTracker::class)->track(...));
        $shown ??= $notices->orderBy('id')->get();
        $this->kept = $this->keepsNotices ? $shown : null;

        $this->words = array_values($shown
            ->filter(static fn (PublicNotice $notice): bool => $notice->publishVisibilityState() === PublishVisibilityStateEnum::published)
            ->map(static fn (PublicNotice $notice): string => $notice->words)
            ->all());

        if ($this->describes instanceof Closure) {
            array_unshift($this->words, ($this->describes)($resolved));
        }

        $this->runOnce('read');
    }

    public function key(): string
    {
        return 'fixture.notices';
    }

    public function supports(FrontendRenderContextData $context): bool
    {
        return true;
    }

    public function metadata(FrontendRenderContextData $context): PublicRenderDataContributionMetadataData
    {
        return new PublicRenderDataContributionMetadataData(
            'notices-v1',
            cacheDependencies: array_map(PublicRenderDataCacheDependencyData::forModel(...), $this->dependsOn),
        );
    }

    public function contribute(FrontendRenderContextData $context): PublicRenderDataContributionData
    {
        $this->builds++;

        if ($this->declaresWhileBuilding) {
            $this->kept?->each(resolve(RenderedModelTracker::class)->track(...));
        }

        $this->runOnce('built');

        return new PublicRenderDataContributionData((object) ['words' => $this->words]);
    }

    public function cacheDependencyModelTypes(): array
    {
        return [PublicNotice::class];
    }

    public function render(RenderHookContext $context): string
    {
        $notices = resolve(FrontendContextReader::class)->renderPayload()->publicPageRenderData?->extensionData($this->key());
        $words = is_object($notices) && isset($notices->words) && is_array($notices->words) ? $notices->words : [];

        return '<aside>' . e(implode(' | ', $words)) . '</aside>';
    }

    private function runOnce(string $moment): void
    {
        $run = $this->once[$moment] ?? null;
        unset($this->once[$moment]);

        if ($run instanceof Closure) {
            $run();
        }
    }
}
