<?php

declare(strict_types=1);

namespace Capell\Core\Data\Upgrade;

use Illuminate\Support\Str;

final readonly class UpgradeReadinessCheckData
{
    public function __construct(
        public string $key,
        public bool $passed,
        public string $message,
        public bool $blocking = false,
    ) {}

    /** The check's name for a person, in their language. A key may end in ":package". */
    public function label(): string
    {
        return (string) match (Str::before($this->key, ':')) {
            'cache_lock' => __('capell-core::upgrade.checks.cache_lock'),
            'database_connectivity' => __('capell-core::upgrade.checks.database_connectivity'),
            'legacy_upgrade_command' => __('capell-core::upgrade.checks.legacy_upgrade_command'),
            'migration_lock_path' => __('capell-core::upgrade.checks.migration_lock_path'),
            'queue_connection' => __('capell-core::upgrade.checks.queue_connection'),
            'upgrade_operation_tables' => __('capell-core::upgrade.checks.upgrade_operation_tables'),
            default => Str::headline(str_replace([':', '/'], ' ', $this->key)),
        };
    }
}
