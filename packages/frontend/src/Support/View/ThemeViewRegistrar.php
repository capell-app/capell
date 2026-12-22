<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\View;

use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Enums\ExtensionContributionType;
use Capell\Core\Octane\Resettable;
use Illuminate\View\FileViewFinder;

final class ThemeViewRegistrar implements Resettable
{
    private ?string $registeredKey = null;

    /** @var list<string> */
    private array $registeredPaths = [];

    /**
     * Paths the application and other packages registered under `capell::`, which stay below the theme.
     *
     * @var list<string>
     */
    private array $sharedPaths = [];

    /**
     * @param  list<string>|null  $fallbackPaths  Exactly these go below the theme. Null keeps what the application and other packages registered.
     */
    public function __construct(
        private readonly FileViewFinder $finder,
        private readonly ?array $fallbackPaths = null,
        private readonly ?RecordsExtensionContributionReceipt $receipts = null,
    ) {}

    /**
     * Register theme view paths under the `capell::` namespace.
     *
     * Paths are provided most-specific first. replaceNamespace() prevents
     * stale paths from a previous request/theme from remaining as fallbacks
     * under Octane or other long-lived workers.
     *
     * @param  list<string>  $paths  Most-specific first.
     */
    public function register(array $paths, string $themeKey): void
    {
        $appOverride = resource_path('themes/' . $themeKey);
        if ($themeKey !== '' && is_dir($appOverride)) {
            array_unshift($paths, $appOverride);
        }

        $paths = array_values(array_unique(array_filter([
            ...$paths,
            ...$this->fallbackPaths(),
        ], fn (string $path): bool => $path !== '')));

        if ($paths === ($this->finder->getHints()['capell'] ?? null) && $themeKey === $this->registeredKey) {
            return;
        }

        $this->replaceNamespace($paths);

        $this->registeredKey = $themeKey;
        $this->registeredPaths = $paths;

        $this->receipts?->recordContribution(
            ExtensionContributionType::Asset,
            'theme-view:' . $themeKey,
            $paths[0] ?? self::class,
            self::class,
            'frontend',
        );
    }

    public function flushOctaneState(): void
    {
        $paths = $this->fallbackPaths();

        $this->replaceNamespace($paths);
        $this->registeredKey = null;
        $this->registeredPaths = $paths;
    }

    /**
     * Anything in the namespace that this registrar did not put there, including paths added since its last change.
     *
     * @return list<string>
     */
    private function sharedPaths(): array
    {
        $current = array_filter($this->finder->getHints()['capell'] ?? [], is_string(...));

        return $this->sharedPaths = array_values(array_unique([
            ...$this->sharedPaths,
            ...array_diff($current, $this->registeredPaths),
        ]));
    }

    /**
     * @return list<string>
     */
    private function fallbackPaths(): array
    {
        if ($this->fallbackPaths !== null) {
            return $this->fallbackPaths;
        }

        return array_values(array_unique([...$this->sharedPaths(), dirname(__DIR__, 3) . '/resources/views']));
    }

    /** @param list<string> $paths */
    private function replaceNamespace(array $paths): void
    {
        // FileViewFinder caches resolved names independently from namespace
        // hints. Clear it whenever a long-lived worker changes theme chains.
        $this->finder->flush();
        $this->finder->replaceNamespace('capell', $paths);
    }
}
