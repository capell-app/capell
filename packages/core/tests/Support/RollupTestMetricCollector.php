<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support;

use Capell\Core\Contracts\Metrics\CollectsDailyMetrics;
use Capell\Core\Data\Metrics\MetricCollectionResultData;
use Capell\Core\Data\Metrics\MetricSampleData;
use Capell\Core\Data\Metrics\MetricValueData;
use Capell\Core\Enums\Metrics\MetricCollectionStatus;
use Closure;
use Override;

final class RollupTestMetricCollector implements CollectsDailyMetrics
{
    /** Run while the collector reads, as time passing during a long read. */
    public static ?Closure $whileReading = null;

    #[Override]
    public function definitions(): array
    {
        return [rollupTestDefinition()];
    }

    #[Override]
    public function collect(string $day, array $scopes): MetricCollectionResultData
    {
        if (self::$whileReading instanceof Closure) {
            (self::$whileReading)();
        }

        $definition = rollupTestDefinition();
        $scope = $scopes[0];
        $sample = new MetricSampleData(
            $definition->identity,
            $definition->semanticHash(),
            $day,
            $scope,
            $definition->representation,
            MetricValueData::integer(7),
        );

        return new MetricCollectionResultData(
            MetricCollectionStatus::Complete,
            $day,
            [$scope],
            [$sample],
            'fixture:' . $day,
            hash('sha256', '7'),
            null,
        );
    }
}
