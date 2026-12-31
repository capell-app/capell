<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;

/**
 * Flags cache stores that cannot be shared between application nodes.
 *
 * Capell builds correctness guarantees on Cache::lock — most importantly the
 * upgrade lock, which is what stops two nodes running migrations at once. Those
 * locks are only as global as the store behind them, and the file and array
 * drivers are private to a single node or even a single process.
 *
 * Single-node hosting is perfectly fine on the file driver, so this is a warning
 * that explains the constraint rather than a failure.
 */
final class SharedCacheStoreCheck extends AbstractDoctorCheck
{
    /** @var list<string> */
    private const array NODE_LOCAL_DRIVERS = ['file', 'array', 'null'];

    protected function id(): string
    {
        return 'core.cache.shared-store';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $label = (string) __('capell-core::doctor.shared_cache.label');
        $storeName = (string) config('cache.default');
        $driver = (string) config(sprintf('cache.stores.%s.driver', $storeName));
        $multiNode = config('capell.multi_node', false) === true;
        $evidence = ['store' => $storeName, 'driver' => $driver, 'multi_node' => $multiNode];

        if ($driver === '') {
            return new DoctorCheckResultData(
                $label,
                true,
                (string) __('capell-core::doctor.shared_cache.no_driver', ['store' => $storeName]),
                severity: $this->severity(),
                evidence: $evidence,
            );
        }

        if (! in_array($driver, self::NODE_LOCAL_DRIVERS, true)) {
            return new DoctorCheckResultData(
                $label,
                true,
                (string) __('capell-core::doctor.shared_cache.shared', ['store' => $storeName, 'driver' => $driver]),
                severity: $this->severity(),
                evidence: $evidence,
            );
        }

        if (! $multiNode) {
            return new DoctorCheckResultData(
                $label,
                true,
                (string) __('capell-core::doctor.shared_cache.single_node', ['store' => $storeName, 'driver' => $driver]),
                severity: $this->severity(),
                evidence: $evidence,
            );
        }

        return new DoctorCheckResultData(
            $label,
            false,
            (string) __('capell-core::doctor.shared_cache.local', ['store' => $storeName, 'driver' => $driver]),
            (string) __('capell-core::doctor.shared_cache.remediation'),
            severity: $this->severity(),
            evidence: $evidence,
        );
    }
}
