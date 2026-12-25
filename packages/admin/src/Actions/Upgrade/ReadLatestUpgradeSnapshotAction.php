<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Upgrade;

use Capell\Admin\Data\Upgrade\UpgradeAdvisorySnapshotData;
use Capell\Admin\Data\Upgrade\UpgradeNoticeData;
use Capell\Core\Actions\Upgrade\ResolveInstalledComposerVersionsAction;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\Support\TableName;
use Capell\Core\Support\Url\ExternalHttpsUrl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class ReadLatestUpgradeSnapshotAction
{
    use AsFake;
    use AsObject;

    private const string UPDATE_ADVISORY_SNAPSHOTS_TABLE = 'marketplace_update_advisory_snapshots';

    public function handle(): ?UpgradeAdvisorySnapshotData
    {
        if (! Schema::hasTable(TableName::resolve(self::UPDATE_ADVISORY_SNAPSHOTS_TABLE))) {
            return null;
        }

        try {
            $snapshot = DB::table(TableName::resolve(self::UPDATE_ADVISORY_SNAPSHOTS_TABLE))
                ->latest('checked_at')
                ->first();
        } catch (Throwable) {
            return null;
        }

        if ($snapshot === null) {
            return null;
        }

        return new UpgradeAdvisorySnapshotData(
            updates: $this->stillAhead($this->decodeNoticeList($snapshot->updates ?? null)),
            advisories: $this->decodeNoticeList($snapshot->advisories ?? null),
            checked_at: filled($snapshot->checked_at ?? null)
                ? CarbonImmutable::parse($snapshot->checked_at)
                : null,
            capell_version: is_string($snapshot->capell_version ?? null)
                ? $snapshot->capell_version
                : null,
        );
    }

    /**
     * A stored answer outlives the versions it was about. After an update, a notice for a version the site now has
     * or has passed is no longer true, and with the check switched off no newer answer would replace it.
     *
     * @param  array<int, array<string, mixed>>  $updates
     * @return array<int, array<string, mixed>>
     */
    private function stillAhead(array $updates): array
    {
        /** @var array<string, string> $installed */
        $installed = ResolveInstalledComposerVersionsAction::run();
        $release = static fn (string $version): ?string => preg_match('/^v?(\d+(\.\d+){1,3})$/', $version, $parts) === 1 ? $parts[1] : null;

        return array_values(array_filter($updates, static function (array $update) use ($installed, $release): bool {
            $notice = UpgradeNoticeData::fromPayload($update);
            $target = $release($notice->recommendedVersion);

            if ($target === null || $notice->composerNames === []) {
                return true;
            }

            foreach ($notice->composerNames as $name) {
                $current = $release($installed[$name] ?? '');

                if ($current === null || version_compare($current, $target, '<')) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function decodeNoticeList(mixed $value): array
    {
        if (is_array($value)) {
            return $this->withSafeUrls(array_values(array_filter($value, is_array(...))));
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = JsonCodec::decodeArray($value);

        return $this->withSafeUrls(array_values(array_filter($decoded, is_array(...))));
    }

    /**
     * Snapshots are stored from a remote response and may predate the writer's own
     * validation, so every link field is checked again on the way out: only an absolute
     * https URL survives and the upgrade page renders no link for anything else.
     *
     * @param  array<int|string, mixed>  $notices
     * @return array<int, array<string, mixed>>
     */
    private function withSafeUrls(array $notices): array
    {
        /** @var array<int, array<string, mixed>> */
        return array_map($this->safeUrlsIn(...), $notices);
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @return array<int|string, mixed>
     */
    private function safeUrlsIn(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->safeUrlsIn($item);

                continue;
            }

            if (is_string($key) && preg_match('/(^|_)url$/i', $key) === 1) {
                $value[$key] = ExternalHttpsUrl::sanitise($item);
            }
        }

        return $value;
    }
}
