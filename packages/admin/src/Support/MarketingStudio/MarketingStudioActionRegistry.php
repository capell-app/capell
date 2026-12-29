<?php

declare(strict_types=1);

namespace Capell\Admin\Support\MarketingStudio;

use Capell\Admin\Data\MarketingStudioActionData;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;

/** @extends AbstractKeyedRegistry<MarketingStudioActionData> */
#[Singleton]
class MarketingStudioActionRegistry extends AbstractKeyedRegistry
{
    public function register(MarketingStudioActionData $action): void
    {
        if ($action->key !== '') {
            $this->setItem($action->key, $action);
        }
    }

    /** @return array<string, list<MarketingStudioActionData>> */
    public function groupedVisibleActions(): array
    {
        return collect($this->allItems())
            ->filter(fn (MarketingStudioActionData $action): bool => $action->isVisible())
            ->sortBy([
                fn (MarketingStudioActionData $first, MarketingStudioActionData $second): int => $first->section->caseOrdinal() <=> $second->section->caseOrdinal(),
                fn (MarketingStudioActionData $first, MarketingStudioActionData $second): int => $first->sort <=> $second->sort,
                fn (MarketingStudioActionData $first, MarketingStudioActionData $second): int => $first->resolvedLabel() <=> $second->resolvedLabel(),
            ])
            ->groupBy(fn (MarketingStudioActionData $action): string => $action->section->value)
            ->map(fn (Collection $actions): array => array_values($actions->values()->all()))
            ->all();
    }
}
