<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Diagnostics;

use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Support\Auth\AccountLinkAddress;
use Capell\Core\Enums\PackageCacheState;
use Capell\Core\Enums\SchemaProbeResult;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Diagnostics\Checks\QueueWorkerCheck;
use Capell\Core\Support\Diagnostics\SchedulerHeartbeat;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class BuildProductionEnvironmentDiagnosticsAction
{
    use AsFake;
    use AsObject;

    /**
     * @return list<DiagnosticCheckData>
     */
    public function handle(): array
    {
        return [
            $this->appUrlCheck(),
            $this->appKeyCheck(),
            $this->appEnvironmentCheck(),
            $this->debugModeCheck(),
            $this->cacheStoreCheck(),
            $this->databaseCacheTableCheck(),
            $this->queueConnectionCheck(),
            $this->queueJobsTableCheck(),
            $this->schedulerCheck(),
            $this->queueWorkerCheck(),
            $this->failedJobsTableCheck(),
            $this->sessionDriverCheck(),
            $this->trustedProxiesCheck(),
            $this->writablePathCheck((string) __('capell-admin::diagnostics.storage_path'), storage_path(), 'storage'),
            $this->writablePathCheck((string) __('capell-admin::diagnostics.bootstrap_cache_path'), base_path('bootstrap/cache'), 'bootstrap/cache'),
            $this->packageCacheCheck(),
        ];
    }

    /**
     * Production boots from the package cache without rediscovering, so a cache older than the
     * installed Composer packages hides new packages or breaks every request after a removal.
     */
    private function packageCacheCheck(): DiagnosticCheckData
    {
        $freshness = resolve(PackageCacheFreshness::class);
        $state = $freshness->state();
        $production = app()->environment('production');
        $label = (string) __('capell-admin::diagnostics.package_cache');

        if ($state === PackageCacheState::Current || ($state === PackageCacheState::Missing && ! $production)) {
            return new DiagnosticCheckData(
                status: 'green',
                label: $label,
                detail: $state === PackageCacheState::Current
                    ? (string) __('capell-admin::diagnostics.package_cache_current')
                    : (string) __('capell-admin::diagnostics.package_cache_on_demand'),
            );
        }

        return new DiagnosticCheckData(
            status: $production ? 'red' : 'amber',
            label: $label,
            detail: match ($state) {
                PackageCacheState::RebuildFailed => (string) __('capell-admin::diagnostics.package_cache_rebuild_failed', ['exception' => $freshness->rebuildFailure()]),
                PackageCacheState::Missing => (string) __('capell-admin::diagnostics.package_cache_missing'),
                PackageCacheState::Incomplete => (string) __('capell-admin::diagnostics.package_cache_incomplete', ['packages' => implode(' ', $freshness->leftOut())]),
                default => (string) __('capell-admin::diagnostics.package_cache_stale'),
            },
            remediation: (string) __('capell-admin::diagnostics.package_cache_remediation'),
        );
    }

    private function appUrlCheck(): DiagnosticCheckData
    {
        $configuredAppUrl = config('app.url', '');
        $appUrl = is_string($configuredAppUrl) ? $configuredAppUrl : '';

        if ($appUrl === '' || ! str_starts_with($appUrl, 'http')) {
            return new DiagnosticCheckData(
                status: 'red',
                label: (string) __('capell-admin::diagnostics.app_url'),
                detail: (string) __('capell-admin::diagnostics.app_url_invalid'),
                remediation: (string) __('capell-admin::diagnostics.app_url_remediation'),
            );
        }

        if (resolve(AccountLinkAddress::class)->recentlyMoved()) {
            return new DiagnosticCheckData(
                status: 'amber',
                label: (string) __('capell-admin::diagnostics.app_url'),
                detail: (string) __('capell-admin::diagnostics.app_url_account_links', ['url' => $appUrl]),
                remediation: (string) __('capell-admin::diagnostics.app_url_account_links_remediation'),
            );
        }

        if (str_contains($appUrl, 'localhost') || str_contains($appUrl, '127.0.0.1')) {
            return new DiagnosticCheckData(
                status: $this->runsOnThisComputerOnly() ? DiagnosticCheckData::NOTE : 'amber',
                label: (string) __('capell-admin::diagnostics.app_url'),
                detail: (string) __('capell-admin::diagnostics.app_url_detail', ['url' => $appUrl]),
                remediation: (string) __('capell-admin::diagnostics.app_url_local_remediation'),
            );
        }

        return new DiagnosticCheckData(
            status: 'green',
            label: (string) __('capell-admin::diagnostics.app_url'),
            detail: (string) __('capell-admin::diagnostics.app_url_detail', ['url' => $appUrl]),
        );
    }

    private function appKeyCheck(): DiagnosticCheckData
    {
        $key = config('app.key');
        $configured = is_string($key) && trim($key) !== '';

        return new DiagnosticCheckData(
            status: $configured ? 'green' : 'red',
            label: (string) __('capell-admin::diagnostics.app_key'),
            detail: $configured
                ? (string) __('capell-admin::diagnostics.app_key_configured')
                : (string) __('capell-admin::diagnostics.app_key_missing'),
            remediation: $configured ? null : (string) __('capell-admin::diagnostics.app_key_remediation'),
        );
    }

    private function appEnvironmentCheck(): DiagnosticCheckData
    {
        $environment = $this->stringConfig('app.env', 'production');
        $productionLike = $this->isProduction();

        return new DiagnosticCheckData(
            status: match (true) {
                $productionLike => 'green',
                $this->runsOnThisComputerOnly() => DiagnosticCheckData::NOTE,
                default => 'amber',
            },
            label: (string) __('capell-admin::diagnostics.app_environment'),
            detail: (string) __('capell-admin::diagnostics.app_environment_detail', ['environment' => $environment]),
            remediation: $productionLike ? null : (string) __('capell-admin::diagnostics.app_environment_remediation'),
        );
    }

    private function debugModeCheck(): DiagnosticCheckData
    {
        $debug = $this->booleanConfig('app.debug', false);

        return new DiagnosticCheckData(
            status: $debug ? 'red' : 'green',
            label: (string) __('capell-admin::diagnostics.debug_mode'),
            detail: $debug
                ? (string) __('capell-admin::diagnostics.debug_mode_enabled')
                : (string) __('capell-admin::diagnostics.debug_mode_disabled'),
            remediation: $debug ? (string) __('capell-admin::diagnostics.debug_mode_remediation') : null,
        );
    }

    private function cacheStoreCheck(): DiagnosticCheckData
    {
        $store = $this->stringConfig('cache.default', 'unknown');

        return new DiagnosticCheckData(
            status: $store === 'array' ? 'amber' : 'green',
            label: (string) __('capell-admin::diagnostics.cache_store'),
            detail: (string) __('capell-admin::diagnostics.cache_store_detail', ['store' => $store]),
            remediation: $store === 'array' ? (string) __('capell-admin::diagnostics.cache_store_remediation') : null,
        );
    }

    private function databaseCacheTableCheck(): DiagnosticCheckData
    {
        $store = $this->stringConfig('cache.default', 'unknown');
        $table = $this->stringConfig('cache.stores.database.table', 'cache');

        if ($store !== 'database') {
            return new DiagnosticCheckData(
                status: 'green',
                label: (string) __('capell-admin::diagnostics.database_cache_table'),
                detail: (string) __('capell-admin::diagnostics.database_cache_table_not_required', ['store' => $store]),
            );
        }

        $tableResult = resolve(RuntimeSchemaState::class)->tableResult($table);

        if ($tableResult === SchemaProbeResult::Failed) {
            return $this->unverifiableTableCheck(
                label: (string) __('capell-admin::diagnostics.database_cache_table'),
                table: $table,
            );
        }

        $tableExists = $tableResult->exists();

        return new DiagnosticCheckData(
            status: $tableExists ? 'green' : 'red',
            label: (string) __('capell-admin::diagnostics.database_cache_table'),
            detail: $tableExists
                ? (string) __('capell-admin::diagnostics.database_cache_table_exists', ['table' => $table])
                : (string) __('capell-admin::diagnostics.database_cache_table_missing', ['table' => $table]),
            remediation: $tableExists ? null : (string) __('capell-admin::diagnostics.database_cache_table_remediation'),
        );
    }

    private function queueConnectionCheck(): DiagnosticCheckData
    {
        $connection = $this->stringConfig('queue.default', 'sync');

        return new DiagnosticCheckData(
            status: match (true) {
                $connection !== 'sync' => 'green',
                $this->runsOnThisComputerOnly() => DiagnosticCheckData::NOTE,
                default => 'amber',
            },
            label: (string) __('capell-admin::diagnostics.queue_connection'),
            detail: (string) __('capell-admin::diagnostics.queue_connection_detail', ['connection' => $connection]),
            remediation: $connection === 'sync' ? (string) __('capell-admin::diagnostics.queue_connection_remediation') : null,
        );
    }

    private function queueJobsTableCheck(): DiagnosticCheckData
    {
        $connection = $this->stringConfig('queue.default', 'sync');
        $table = $this->stringConfig('queue.connections.database.table', 'jobs');

        if ($connection !== 'database') {
            return new DiagnosticCheckData(
                status: 'green',
                label: (string) __('capell-admin::diagnostics.queue_jobs_table'),
                detail: (string) __('capell-admin::diagnostics.queue_jobs_table_not_required', ['connection' => $connection]),
            );
        }

        $tableResult = resolve(RuntimeSchemaState::class)->tableResult($table);

        if ($tableResult === SchemaProbeResult::Failed) {
            return $this->unverifiableTableCheck(
                label: (string) __('capell-admin::diagnostics.queue_jobs_table'),
                table: $table,
            );
        }

        $tableExists = $tableResult->exists();

        return new DiagnosticCheckData(
            status: $tableExists ? 'green' : 'red',
            label: (string) __('capell-admin::diagnostics.queue_jobs_table'),
            detail: $tableExists
                ? (string) __('capell-admin::diagnostics.queue_jobs_table_exists', ['table' => $table])
                : (string) __('capell-admin::diagnostics.queue_jobs_table_missing', ['table' => $table]),
            remediation: $tableExists ? null : (string) __('capell-admin::diagnostics.queue_jobs_table_remediation'),
        );
    }

    /**
     * Reads the heartbeat Core's schedule records every five minutes. A missing beat is only red in
     * production once the install is older than the staleness window, so a new site is not alarmed
     * before its scheduler has had a chance to run.
     */
    private function schedulerCheck(): DiagnosticCheckData
    {
        $heartbeat = resolve(SchedulerHeartbeat::class);
        $beatAt = $heartbeat->lastBeatAt();
        $production = app()->environment('production');
        $label = (string) __('capell-admin::diagnostics.scheduler');

        if ($beatAt instanceof CarbonImmutable && ! $heartbeat->isStale($beatAt)) {
            return new DiagnosticCheckData(
                status: 'green',
                label: $label,
                detail: (string) __('capell-admin::diagnostics.scheduler_last_run', ['time' => $beatAt->diffForHumans()]),
            );
        }

        if ($beatAt instanceof CarbonImmutable) {
            return new DiagnosticCheckData(
                status: $production ? 'red' : 'amber',
                label: $label,
                detail: (string) __('capell-admin::diagnostics.scheduler_stale', ['time' => $beatAt->diffForHumans()]),
                remediation: (string) __('capell-admin::diagnostics.scheduler_remediation'),
            );
        }

        return new DiagnosticCheckData(
            status: $production && ! $this->installedWithin(SchedulerHeartbeat::STALE_AFTER_SECONDS) ? 'red' : 'amber',
            label: $label,
            detail: (string) __('capell-admin::diagnostics.scheduler_missing'),
            remediation: (string) __('capell-admin::diagnostics.scheduler_remediation'),
        );
    }

    /**
     * The same result as the doctor's queue worker check: red when a monitored queue has no worker,
     * not measured while the scheduler that sends the heartbeat jobs is stopped, which the scheduler row reports.
     */
    private function queueWorkerCheck(): DiagnosticCheckData
    {
        $result = resolve(QueueWorkerCheck::class)->check();

        return new DiagnosticCheckData(
            status: match (true) {
                ! $result->passed => 'red',
                ($result->evidence['state'] ?? null) === QueueWorkerCheck::STATE_SCHEDULER_STOPPED => DiagnosticCheckData::NOT_MEASURED,
                default => 'green',
            },
            label: (string) __('capell-admin::diagnostics.queue_worker'),
            detail: $result->message,
            remediation: $result->remediation,
        );
    }

    private function installedWithin(int $seconds): bool
    {
        try {
            $installedAt = CapellExtension::query()
                ->where('composer_name', 'capell-app/core')
                ->first(['installed_at'])
                ?->installed_at;
        } catch (Throwable) {
            return false;
        }

        return $installedAt instanceof CarbonImmutable
            && $installedAt->diffInSeconds(CarbonImmutable::now()) <= $seconds;
    }

    private function failedJobsTableCheck(): DiagnosticCheckData
    {
        $table = $this->stringConfig('queue.failed.table', 'failed_jobs');
        $tableResult = resolve(RuntimeSchemaState::class)->tableResult($table);

        if ($tableResult === SchemaProbeResult::Failed) {
            return $this->unverifiableTableCheck(
                label: (string) __('capell-admin::diagnostics.failed_jobs_table'),
                table: $table,
            );
        }

        $tableExists = $tableResult->exists();

        return new DiagnosticCheckData(
            status: $tableExists ? 'green' : 'amber',
            label: (string) __('capell-admin::diagnostics.failed_jobs_table'),
            detail: $tableExists
                ? (string) __('capell-admin::diagnostics.failed_jobs_table_exists', ['table' => $table])
                : (string) __('capell-admin::diagnostics.failed_jobs_table_missing', ['table' => $table]),
            remediation: $tableExists ? null : (string) __('capell-admin::diagnostics.failed_jobs_table_remediation'),
        );
    }

    private function sessionDriverCheck(): DiagnosticCheckData
    {
        $driver = $this->stringConfig('session.driver', 'file');

        return new DiagnosticCheckData(
            status: $driver === 'array' ? 'amber' : 'green',
            label: (string) __('capell-admin::diagnostics.session_driver'),
            detail: (string) __('capell-admin::diagnostics.session_driver_detail', ['driver' => $driver]),
            remediation: $driver === 'array' ? (string) __('capell-admin::diagnostics.session_driver_remediation') : null,
        );
    }

    private function unverifiableTableCheck(string $label, string $table): DiagnosticCheckData
    {
        return new DiagnosticCheckData(
            status: 'amber',
            label: $label,
            detail: (string) __('capell-admin::diagnostics.database_table_probe_failed', ['table' => $table]),
            remediation: (string) __('capell-admin::diagnostics.database_table_probe_failed_remediation'),
        );
    }

    /**
     * Only a site that is served through a proxy needs this. A request that a proxy passed on says so in its
     * headers, and Laravel says whether it trusts the sender, wherever the application lists its proxies.
     */
    private function trustedProxiesCheck(): DiagnosticCheckData
    {
        $trustedProxies = config('trustedproxy.proxies', config('app.trusted_proxies'));
        $configured = is_array($trustedProxies)
            ? $trustedProxies !== []
            : is_string($trustedProxies) && $trustedProxies !== '';
        $configured = $configured || request()->isFromTrustedProxy();

        $behindProxy = $this->cameThroughProxy();

        return new DiagnosticCheckData(
            status: match (true) {
                $configured => 'green',
                $behindProxy => 'amber',
                default => DiagnosticCheckData::NOT_CONFIGURED,
            },
            label: (string) __('capell-admin::diagnostics.trusted_proxies'),
            detail: match (true) {
                $configured => (string) __('capell-admin::diagnostics.trusted_proxies_configured'),
                $behindProxy => (string) __('capell-admin::diagnostics.trusted_proxies_missing'),
                default => (string) __('capell-admin::diagnostics.trusted_proxies_not_used'),
            },
            remediation: $configured ? null : (string) __('capell-admin::diagnostics.trusted_proxies_remediation'),
        );
    }

    private function cameThroughProxy(): bool
    {
        return array_any(
            ['Forwarded', 'X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'X-Real-IP', 'CF-Connecting-IP'],
            static fn (string $header): bool => request()->headers->has($header),
        );
    }

    /**
     * A copy on somebody's own computer. The address in the settings is not enough: a public site that was left on
     * localhost has a real fault, so the address this request came in on has to be local too, with no proxy between.
     */
    private function runsOnThisComputerOnly(): bool
    {
        return ! $this->isProduction()
            && $this->isLocalHost((string) parse_url($this->stringConfig('app.url', ''), PHP_URL_HOST))
            && $this->isLocalHost(request()->getHost())
            && ! $this->cameThroughProxy();
    }

    private function isLocalHost(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }

    private function isProduction(): bool
    {
        return in_array($this->stringConfig('app.env', 'production'), ['production', 'prod'], true);
    }

    private function writablePathCheck(string $label, string $path, string $relativePath): DiagnosticCheckData
    {
        $displayPath = config('app.debug') ? $path : $relativePath;

        return new DiagnosticCheckData(
            status: is_dir($path) && is_writable($path) ? 'green' : 'red',
            label: $label,
            detail: is_dir($path) && is_writable($path)
                ? (string) __('capell-admin::diagnostics.path_writable', ['path' => $displayPath])
                : (string) __('capell-admin::diagnostics.path_not_writable', ['path' => $displayPath]),
            remediation: is_dir($path) && is_writable($path) ? null : (string) __('capell-admin::diagnostics.path_writable_remediation'),
            path: $displayPath,
        );
    }

    private function stringConfig(string $key, string $default): string
    {
        $value = config($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    private function booleanConfig(string $key, bool $default): bool
    {
        $value = config($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
        }

        return $default;
    }
}
