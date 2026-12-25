<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Upgrade;

use Capell\Admin\Data\Upgrade\UpgradeAdvisorySnapshotData;
use Capell\Admin\Data\Upgrade\UpgradeNoticeData;
use Capell\Core\Actions\Upgrade\ResolveInstalledComposerVersionsAction;
use Capell\Core\Support\Http\OutboundHttp;
use Capell\Core\Support\Http\OutboundHttpPolicy;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * Reads the newest version of each installed Capell package from Packagist, the public list Composer uses.
 * The requests carry the package's name and nothing about the site: no address, version or list.
 */
final class CheckPackagistForUpdatesAction
{
    use AsFake;
    use AsObject;

    public const string URL = 'https://repo.packagist.org/p2/%s.json';

    /** Somebody may be waiting for the answer, so a slow list ends the check with what is known by then. */
    private const int BUDGET_SECONDS = 20;

    private const string CORE = 'capell-app/core';

    public function handle(): bool
    {
        /** @var array<string, string> $installed */
        $installed = ResolveInstalledComposerVersionsAction::run();
        // Core first: without an answer about Core there is nothing worth recording.
        $names = array_unique([self::CORE, ...array_keys($installed)]);
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $updates = [];

        try {
            foreach ($names as $name) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $newest = $this->newestVersion($name);
                $current = $installed[$name] ?? '';
                if ($newest === null) {
                    continue;
                }

                if (! $this->isRelease($current)) {
                    continue;
                }

                if (version_compare(ltrim($newest, 'v'), ltrim($current, 'v'), '<=')) {
                    continue;
                }

                $updates[] = [
                    'notice_id' => sprintf('update-%s-%s', str_replace('/', '-', $name), ltrim($newest, 'v')),
                    'title' => (string) __('capell-admin::generic.update_notice_title', ['package' => $name, 'version' => ltrim($newest, 'v')]),
                    'composer_name' => $name,
                    'installed_version' => ltrim($current, 'v'),
                    'recommended_version' => ltrim($newest, 'v'),
                ];
            }
        } catch (Throwable $throwable) {
            Log::warning('capell-admin: the update check could not read the public package list', ['error' => $throwable->getMessage()]);

            return false;
        }

        RecordUpgradeSnapshotAction::run(
            source: 'packagist',
            updates: $updates,
            advisories: $this->advisoriesStillOpen($installed),
            capellVersion: $installed[self::CORE] ?? null,
        );

        return true;
    }

    private function newestVersion(string $name): ?string
    {
        $url = sprintf(self::URL, $name);
        $timeout = config('capell-admin.upgrades.api_timeout_seconds', 10);
        $response = OutboundHttp::guarded(OutboundHttpPolicy::configuredEndpoint($url, is_numeric($timeout) ? (int) $timeout : 10))
            ->acceptJson()
            ->get($url);

        // An extension that is not on the public list is not an error; it has its own place to say what is new.
        if ($response->notFound() && $name !== self::CORE) {
            return null;
        }

        throw_unless($response->successful(), RuntimeException::class, sprintf('%s answered %d.', $url, $response->status()));

        $releases = $response->json('packages.' . $name);
        $versions = array_filter(
            array_column(is_array($releases) ? $releases : [], 'version'),
            fn (mixed $version): bool => is_string($version) && $this->isRelease($version),
        );
        usort($versions, static fn (string $first, string $second): int => version_compare(ltrim($second, 'v'), ltrim($first, 'v')));

        return $versions[0] ?? null;
    }

    private function isRelease(string $version): bool
    {
        return preg_match('/^v?\d+(\.\d+){1,3}$/', $version) === 1;
    }

    /**
     * The public list knows no advisories. The newest snapshot is the one that is shown, so what the Marketplace
     * reported stays until the package it is about has moved on.
     *
     * @param  array<string, string>  $installed
     * @return array<int, array<string, mixed>>
     */
    private function advisoriesStillOpen(array $installed): array
    {
        $snapshot = ReadLatestUpgradeSnapshotAction::run();

        if (! $snapshot instanceof UpgradeAdvisorySnapshotData) {
            return [];
        }

        return array_values(array_filter($snapshot->advisories, static function (array $advisory) use ($installed): bool {
            $notice = UpgradeNoticeData::fromPayload($advisory);

            return $notice->installedVersion === '' || array_any(
                $notice->composerNames,
                static fn (string $name): bool => ltrim($installed[$name] ?? '', 'v') === ltrim($notice->installedVersion, 'v'),
            );
        }));
    }
}
