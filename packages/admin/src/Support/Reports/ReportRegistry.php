<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Reports;

use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Illuminate\Container\Attributes\Singleton;

/**
 * Resolve report mutations through CapellAdmin so deferred declarations are prepared first.
 *
 * @extends AbstractKeyedRegistry<ReportDefinitionData>
 */
#[Singleton]
final class ReportRegistry extends AbstractKeyedRegistry
{
    public function register(ReportDefinitionData $report): void
    {
        if ($report->key === '') {
            return;
        }

        $this->setItem($report->key, $report);
    }

    public function get(string $key): ?ReportDefinitionData
    {
        return $this->getItem($key);
    }

    public function has(string $key): bool
    {
        return $this->hasItem($key);
    }

    /** @return array<string, ReportDefinitionData> */
    public function all(): array
    {
        return collect($this->allItems())
            ->sortBy([
                fn (ReportDefinitionData $first, ReportDefinitionData $second): int => $first->package <=> $second->package,
                fn (ReportDefinitionData $first, ReportDefinitionData $second): int => $first->category <=> $second->category,
                fn (ReportDefinitionData $first, ReportDefinitionData $second): int => $first->navigationSort <=> $second->navigationSort,
                fn (ReportDefinitionData $first, ReportDefinitionData $second): int => $first->resolvedLabel() <=> $second->resolvedLabel(),
            ])
            ->all();
    }

    /** @return list<class-string> */
    public function pageClasses(): array
    {
        return array_values(collect($this->all())
            ->pluck('pageClass')
            ->unique()
            ->values()
            ->all());
    }

    public function clear(): void
    {
        $this->clearItems();
    }
}
