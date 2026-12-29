<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Bridges;

use Capell\Admin\Contracts\Bridges\AdminBridge;
use Capell\Admin\Data\Bridges\AdminBridgeContextData;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\App;

#[Singleton]
final class AdminBridgeRegistry
{
    /** @var array<string, array<class-string<AdminBridge>, class-string<AdminBridge>>> */
    private array $bridges = [];

    private int $revision = 0;

    /**
     * @param  class-string<AdminBridge>  $bridgeClass
     */
    public function register(string $packageName, string $bridgeClass): void
    {
        if (isset($this->bridges[$packageName][$bridgeClass])) {
            return;
        }

        $this->bridges[$packageName][$bridgeClass] = $bridgeClass;
        $this->revision++;
    }

    /**
     * @return list<class-string<AdminBridge>>
     */
    public function classes(string $packageName): array
    {
        return array_values($this->bridges[$packageName] ?? []);
    }

    /** @return list<string> */
    public function packageNames(): array
    {
        return array_keys($this->bridges);
    }

    public function revision(): int
    {
        return $this->revision;
    }

    /**
     * @return list<AdminBridge>
     */
    public function enabledBridges(AdminBridgeContextData $context): array
    {
        return array_values(collect($this->classes($context->packageName))
            ->map(static fn (string $bridgeClass): AdminBridge => App::make($bridgeClass))
            ->filter(static fn (AdminBridge $bridge): bool => $bridge->isEnabled($context))
            ->values()
            ->all());
    }

    public function clear(): void
    {
        if ($this->bridges === []) {
            return;
        }

        $this->bridges = [];
        $this->revision++;
    }
}
