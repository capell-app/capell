<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\CheckForUpdatesAction;
use Capell\Admin\Actions\Upgrade\BuildUpgradeSummaryAction;
use Capell\Admin\Actions\Upgrade\QueueCapellUpgradeAction;
use Capell\Admin\Actions\Upgrade\ReadLatestUpgradeSnapshotAction;
use Capell\Admin\Data\Upgrade\UpgradeAdvisorySnapshotData;
use Capell\Admin\Data\Upgrade\UpgradeNoticeData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\Upgrade\ComposerUpdateCommand;
use Capell\Admin\Support\Upgrade\UpgradePageHook;
use Capell\Core\Actions\Upgrade\BuildUpgradeReadinessReportAction;
use Capell\Core\Data\Upgrade\UpgradeReadinessReportData;
use Capell\Core\Enums\Upgrade\UpgradeRunEventLevel;
use Capell\Core\Enums\Upgrade\UpgradeRunStatus;
use Capell\Core\Enums\Upgrade\UpgradeStage;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Models\UpgradeRunEvent;
use Capell\Core\Support\TableName;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Override;
use Throwable;
use UnitEnum;

/**
 * @phpstan-type Notice array<string, mixed>
 */
class UpgradePage extends Page
{
    use HasCapellPageShield;

    /** Where a package that can run the update shows its button. What it renders takes the place of the command. */
    public const string UPDATE_EVERYTHING_HOOK = UpgradePageHook::UPDATE_EVERYTHING;

    private const string UPDATE_NOTICE_DISMISSALS_TABLE = 'marketplace_update_notice_dismissals';

    public ?string $lastOutput = null;

    public ?int $lastExitCode = null;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCloudArrowUp;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::CloudArrowUp;

    protected static ?string $slug = 'upgrade';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 1;

    protected string $view = 'capell-admin::filament.pages.upgrade';

    private ?UpgradeReadinessReportData $readinessReport = null;

    private ?UpgradeRun $currentOrLastUpgradeRun = null;

    /** @var array<int, UpgradeRunEvent>|null */
    private ?array $recentUpgradeRunEvents = null;

    /** @var array<string, true>|null */
    private ?array $dismissedNoticeIds = null;

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.upgrade');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Settings;
    }

    #[Override]
    public static function getNavigationBadge(): ?string
    {
        return BuildUpgradeSummaryAction::run()->navigationBadge;
    }

    #[Override]
    public static function getNavigationBadgeColor(): string|array|null
    {
        return BuildUpgradeSummaryAction::run()->navigationBadgeColor;
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::heading.upgrade');
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::generic.upgrade_info');
    }

    public function latestAdvisorySnapshot(): ?UpgradeAdvisorySnapshotData
    {
        return ReadLatestUpgradeSnapshotAction::run();
    }

    public function installedCapellVersion(): string
    {
        return $this->knownInstalledCapellVersion()
            ?? (string) __('capell-admin::generic.unknown');
    }

    public function targetCapellVersion(): string
    {
        return $this->coreUpdateTargetVersion()
            ?? (string) __('capell-admin::generic.no_core_update_target');
    }

    /**
     * One plain sentence for the top of the page: what is installed, and whether Capell knows of anything newer.
     */
    public function updateStatusHeadline(): string
    {
        $installed = $this->knownInstalledCapellVersion();
        $target = $this->coreUpdateTargetVersion();

        if ($target !== null && $installed === null) {
            return (string) __('capell-admin::generic.update_status_available_unknown_installed', ['target' => $target]);
        }

        if ($target !== null) {
            return (string) __('capell-admin::generic.update_status_available', [
                'current' => $installed,
                'target' => $target,
            ]);
        }

        // Whether a check has run comes from the recorded check, not from whether the installed version is known.
        if (! $this->latestAdvisorySnapshot() instanceof UpgradeAdvisorySnapshotData) {
            return $installed === null
                ? (string) __('capell-admin::generic.update_status_not_checked')
                : (string) __('capell-admin::generic.update_status_not_checked_installed', ['current' => $installed]);
        }

        if ($installed === null) {
            return (string) __('capell-admin::generic.update_status_up_to_date_unknown_installed');
        }

        return (string) __('capell-admin::generic.update_status_up_to_date', ['current' => $installed]);
    }

    public function looksForUpdates(): bool
    {
        return CheckForUpdatesAction::isTurnedOn();
    }

    /** Whether the page has the Check now button. */
    public function offersCheck(): bool
    {
        return CheckForUpdatesAction::configuredChoice() !== false;
    }

    public function updateCheckOffNote(): string
    {
        return $this->offersCheck()
            ? (string) __('capell-admin::generic.update_check_off')
            : (string) __('capell-admin::generic.update_check_off_configured');
    }

    public function updateDistanceLabel(): string
    {
        $versionsBehind = collect($this->updateNotices())
            ->map(fn (array $notice): ?int => $this->noticeData($notice)->versionsBehind)
            ->filter(fn (?int $versionsBehind): bool => $versionsBehind !== null)
            ->max();

        if (! is_int($versionsBehind)) {
            return $this->offersCheck() ? (string) __('capell-admin::generic.update_distance_unknown') : '';
        }

        if ($versionsBehind === 0) {
            return (string) __('capell-admin::generic.update_distance_current');
        }

        return trans_choice('capell-admin::generic.update_distance_behind', $versionsBehind, [
            'count' => $versionsBehind,
        ]);
    }

    /**
     * @return array{security: int, bugfix: int, feature: int, major: int, package: int, total: int}
     */
    public function updateSummaryCounts(): array
    {
        $counts = [
            'security' => count($this->securityAdvisories()),
            'bugfix' => count($this->bugAdvisories()),
            'feature' => 0,
            'major' => 0,
            'package' => count($this->updateNotices()),
            'total' => 0,
        ];

        foreach ($this->updateNotices() as $notice) {
            $type = $this->noticeUpdateType($notice);

            if (array_key_exists($type, $counts)) {
                $counts[$type]++;
            }
        }

        $counts['total'] = $counts['security'] + $counts['bugfix'] + $counts['package'];

        return $counts;
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeUpdateType(array $notice): string
    {
        return $this->noticeData($notice)->type;
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeImpactLabel(array $notice): string
    {
        $noticeData = $this->noticeData($notice);
        $type = $noticeData->type;
        $severity = $noticeData->severity;

        if ($type === 'major' || in_array($severity, ['critical', 'high'], true)) {
            return (string) __('capell-admin::generic.impact_high');
        }

        if ($type === 'feature' || $severity === 'medium') {
            return (string) __('capell-admin::generic.impact_medium');
        }

        return (string) __('capell-admin::generic.impact_low');
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeVersionLine(array $notice): string
    {
        return (string) __('capell-admin::generic.current_to_target_version', [
            'current' => $this->noticeInstalledVersion($notice),
            'target' => $this->noticeRecommendedVersion($notice),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function securityAdvisories(): array
    {
        $snapshot = $this->latestAdvisorySnapshot();

        if (! $snapshot instanceof UpgradeAdvisorySnapshotData) {
            return [];
        }

        $notices = collect($snapshot->advisories)
            ->filter(fn (array $notice): bool => $this->noticeData($notice)->type === 'security')
            ->sortByDesc(fn (array $notice): int => $this->severityWeight($this->noticeData($notice)->severity))
            ->values()
            ->all();

        return $this->visibleNotices($notices);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function bugAdvisories(): array
    {
        $snapshot = $this->latestAdvisorySnapshot();

        if (! $snapshot instanceof UpgradeAdvisorySnapshotData) {
            return [];
        }

        $notices = collect($snapshot->advisories)
            ->filter(fn (array $notice): bool => $this->noticeData($notice)->type === 'bugfix')
            ->sortByDesc(fn (array $notice): int => $this->severityWeight($this->noticeData($notice)->severity))
            ->values()
            ->all();

        return $this->visibleNotices($notices);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function updateNotices(): array
    {
        $snapshot = $this->latestAdvisorySnapshot();

        if (! $snapshot instanceof UpgradeAdvisorySnapshotData) {
            return [];
        }

        $notices = collect($snapshot->updates)
            ->values()
            ->all();

        return $this->visibleNotices($notices);
    }

    public function checkForUpdates(): null
    {
        try {
            $wasSuccessful = CheckForUpdatesAction::run(askedByPerson: true) === true;
        } catch (Throwable $throwable) {
            Notification::make('update-check-failed')
                ->danger()
                ->title(__('capell-admin::message.update_check_failed'))
                ->body(FailureReason::of($throwable)->toHtml())
                ->send();

            return null;
        }

        Notification::make($wasSuccessful ? 'update-check-complete' : 'update-check-failed')
            ->status($wasSuccessful ? 'success' : 'danger')
            ->title($wasSuccessful
                ? __('capell-admin::message.update_check_complete')
                : __('capell-admin::message.update_check_failed'))
            ->send();

        return null;
    }

    public function dismissNotice(string $noticeId): null
    {
        $userId = auth()->id();

        if (! is_int($userId)) {
            return null;
        }

        $notice = $this->findNotice($noticeId);

        if ($notice === null) {
            Notification::make('update-notice-dismiss-failed')
                ->danger()
                ->title(__('capell-admin::message.update_notice_dismiss_failed'))
                ->send();

            return null;
        }

        try {
            DB::table(TableName::resolve(self::UPDATE_NOTICE_DISMISSALS_TABLE))->updateOrInsert(
                [
                    'user_id' => $userId,
                    'notice_id' => $this->noticeId($notice),
                ],
                [
                    'dismissed_until' => null,
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );
        } catch (Throwable $throwable) {
            Notification::make('update-notice-dismiss-failed')
                ->danger()
                ->title(__('capell-admin::message.update_notice_dismiss_failed'))
                ->body(FailureReason::of($throwable)->toHtml())
                ->send();

            return null;
        }

        Notification::make('update-notice-dismissed')
            ->success()
            ->title(__('capell-admin::message.update_notice_dismissed'))
            ->send();

        return null;
    }

    /**
     * @param  Notice  $notice
     * @return list<string>
     */
    public function noticeComposerNames(array $notice): array
    {
        return $this->noticeData($notice)->composerNames;
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeComposerNamesLabel(array $notice): string
    {
        $names = $this->noticeComposerNames($notice);

        if ($names === []) {
            return (string) __('capell-admin::generic.unknown');
        }

        return implode(', ', $names);
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeInstalledVersion(array $notice): string
    {
        return $this->noticeData($notice)->installedVersion
            ?: (string) __('capell-admin::generic.unknown');
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeRecommendedVersion(array $notice): string
    {
        $recommendedVersion = $this->noticeData($notice)->recommendedVersion;

        if ($recommendedVersion !== '') {
            return $recommendedVersion;
        }

        return $this->noticeFixedVersionsLabel($notice);
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeFixedVersionsLabel(array $notice): string
    {
        $fixedVersions = $notice['fixed_versions'] ?? null;

        if (is_string($fixedVersions) && $fixedVersions !== '') {
            return $fixedVersions;
        }

        if (! is_array($fixedVersions)) {
            return (string) __('capell-admin::generic.unknown');
        }

        $values = collect($fixedVersions)
            ->map(fn (mixed $version, int|string $package): ?string => is_string($version) && $version !== ''
                ? (is_string($package) ? $package . ': ' . $version : $version)
                : null)
            ->filter()
            ->values()
            ->all();

        return $values === [] ? (string) __('capell-admin::generic.unknown') : implode(', ', $values);
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeComposerCommand(array $notice): string
    {
        $composerNames = $this->noticeComposerNames($notice);

        if ($composerNames === []) {
            return (string) __('capell-admin::generic.unknown');
        }

        return ComposerUpdateCommand::for(array_values($composerNames));
    }

    /** The one command for everything the page lists: Core and all extensions together, other makers' included. */
    public function updateEverythingCommand(): string
    {
        $names = [];

        foreach ([...$this->securityAdvisories(), ...$this->bugAdvisories(), ...$this->updateNotices()] as $notice) {
            $names = [...$names, ...$this->noticeComposerNames($notice)];
        }

        // On a production site Laravel asks first, with No already chosen, so the command to copy says --force.
        return ComposerUpdateCommand::for(array_values(array_unique($names))) . ' && php artisan capell:upgrade --force';
    }

    /** The box of a package that can run the update, or an empty string where none can or this person may not. */
    public function updateEverythingBox(): string
    {
        return trim(FilamentView::renderHook(self::UPDATE_EVERYTHING_HOOK, data: [
            'command' => $this->updateEverythingCommand(),
            'hasUpdates' => [...$this->securityAdvisories(), ...$this->bugAdvisories(), ...$this->updateNotices()] !== [],
        ])->toHtml());
    }

    /**
     * @param  Notice  $notice
     */
    public function noticeCanBeDismissed(array $notice): bool
    {
        return $this->noticeId($notice) !== ''
            && ! $this->isPersistentSecurityNotice($notice);
    }

    public function manualUpgradeCommand(bool $dryRun = false): string
    {
        $command = 'php artisan capell:upgrade --force --no-clear-cache';

        return $dryRun ? $command . ' --dry-run' : $command;
    }

    public function readinessReport(): UpgradeReadinessReportData
    {
        return $this->readinessReport ??= BuildUpgradeReadinessReportAction::run();
    }

    public function currentOrLastUpgradeRun(): ?UpgradeRun
    {
        if (! Schema::hasTable(TableName::resolve('capell_upgrade_runs'))) {
            return null;
        }

        return $this->currentOrLastUpgradeRun ??= UpgradeRun::query()
            ->latest('created_at')
            ->first();
    }

    /**
     * @return array<int, UpgradeRunEvent>
     */
    public function recentUpgradeRunEvents(?UpgradeRun $run = null): array
    {
        $run ??= $this->currentOrLastUpgradeRun();

        if (! $run instanceof UpgradeRun) {
            return [];
        }

        if ($this->recentUpgradeRunEvents !== null) {
            return $this->recentUpgradeRunEvents;
        }

        return $this->recentUpgradeRunEvents = $run->events()
            ->oldest('occurred_at')
            ->limit(12)
            ->get()
            ->all();
    }

    public function runStatusLabel(UpgradeRunStatus $status): string
    {
        return (string) __('capell-admin::generic.upgrade_run_status_' . $status->value);
    }

    public function eventLevelLabel(UpgradeRunEventLevel $level): string
    {
        return (string) __('capell-admin::generic.upgrade_event_level_' . $level->value);
    }

    public function upgradeStageLabel(UpgradeStage $stage): string
    {
        return (string) __('capell-admin::generic.upgrade_stage_' . $stage->value);
    }

    /**
     * @return array<int, Action>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkForUpdates')
                ->label(__('capell-admin::button.check_now'))
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (): bool => $this->offersCheck())
                ->requiresConfirmation(fn (): bool => ! $this->looksForUpdates())
                ->modalDescription(fn (): ?string => $this->looksForUpdates() ? null : (string) __('capell-admin::generic.update_check_consent'))
                ->action(fn (): null => $this->checkForUpdates()),
            Action::make('dryRunUpgrade')
                ->label(__('capell-admin::button.preview_changes'))
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->authorize(fn (): bool => $this->canRunUpgrades())
                ->visible(fn (): bool => $this->canRunUpgrades())
                ->action(fn (): null => $this->runUpgrade(dryRun: true)),
            Action::make('runUpgrade')
                ->label(__('capell-admin::button.run_safe_update'))
                ->icon('heroicon-o-cloud-arrow-up')
                ->color('primary')
                ->authorize(fn (): bool => $this->canRunUpgrades())
                ->visible(fn (): bool => $this->canRunUpgrades())
                ->requiresConfirmation()
                ->modalHeading(__('capell-admin::heading.upgrade_confirm'))
                ->modalDescription(__('capell-admin::generic.upgrade_confirm_description'))
                ->action(fn (): null => $this->runUpgrade(dryRun: false)),
        ];
    }

    private function knownInstalledCapellVersion(): ?string
    {
        $snapshot = $this->latestAdvisorySnapshot();

        // Sites install Core as its split package; capell-app/capell is only this monorepo.
        return CapellCore::getInstalledPrettyVersion('capell-app/core')
            ?? CapellCore::getInstalledPrettyVersion('capell-app/capell')
            ?? ($snapshot instanceof UpgradeAdvisorySnapshotData ? $snapshot->capell_version : null);
    }

    private function coreUpdateTargetVersion(): ?string
    {
        $snapshot = $this->latestAdvisorySnapshot();

        if (! $snapshot instanceof UpgradeAdvisorySnapshotData) {
            return null;
        }

        // Read the snapshot before dismissals: hiding a notice must not make a Core release disappear.
        $coreNotice = collect($snapshot->updates)
            ->merge(collect($snapshot->advisories)->filter(
                fn (array $notice): bool => in_array($this->noticeData($notice)->type, ['security', 'bugfix'], true),
            ))
            ->first(fn (array $notice): bool => array_intersect(['capell-app/core', 'capell-app/capell'], $this->noticeComposerNames($notice)) !== []);

        return is_array($coreNotice) ? $this->noticeRecommendedVersion($coreNotice) : null;
    }

    private function runUpgrade(bool $dryRun): null
    {
        abort_unless($this->canRunUpgrades(), 403);

        $result = QueueCapellUpgradeAction::run($dryRun);
        $this->readinessReport = $result->readiness;
        $this->currentOrLastUpgradeRun = null;
        $this->recentUpgradeRunEvents = null;
        $queued = $result->queued();
        $this->lastExitCode = null;
        $this->lastOutput = $queued
            ? (string) __('capell-admin::message.upgrade_queued')
            : (string) __('capell-admin::message.upgrade_manual_required', [
                'command' => $this->manualUpgradeCommand($dryRun),
            ]);

        if (! $queued && $result->readiness->errors !== []) {
            $this->lastOutput .= PHP_EOL . PHP_EOL . Str::of(implode(PHP_EOL, $result->readiness->errors))->toString();
        }

        Notification::make($dryRun ? 'upgrade-preview-complete' : 'upgrade-complete')
            ->status($queued ? 'success' : 'warning')
            ->title($queued
                ? __('capell-admin::message.upgrade_queued')
                : __('capell-admin::message.upgrade_manual_required_short'))
            ->body($queued
                ? __('capell-admin::message.upgrade_queued_body')
                : __('capell-admin::message.upgrade_manual_required_body'))
            ->send();

        return null;
    }

    private function canRunUpgrades(): bool
    {
        $user = auth()->user();

        return $user !== null && CapellAbility::allowsFor($user, CapellPermission::RunUpgrades->name());
    }

    private function severityWeight(string $severity): int
    {
        return match ($severity) {
            'critical' => 400,
            'high' => 300,
            'medium' => 200,
            default => 100,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $notices
     * @return array<int, array<string, mixed>>
     */
    private function visibleNotices(array $notices): array
    {
        return collect($notices)
            ->reject(fn (array $notice): bool => $this->noticeIsDismissed($notice))
            ->values()
            ->all();
    }

    /**
     * @param  Notice  $notice
     */
    private function noticeIsDismissed(array $notice): bool
    {
        if ($this->isPersistentSecurityNotice($notice)) {
            return false;
        }

        $noticeId = $this->noticeId($notice);

        if ($noticeId === '') {
            return false;
        }

        return isset($this->dismissedNoticeIds()[$noticeId]);
    }

    /** @return array<string, true> */
    private function dismissedNoticeIds(): array
    {
        if ($this->dismissedNoticeIds !== null) {
            return $this->dismissedNoticeIds;
        }

        $userId = auth()->id();

        if (! is_int($userId) || ! Schema::hasTable(TableName::resolve(self::UPDATE_NOTICE_DISMISSALS_TABLE))) {
            return $this->dismissedNoticeIds = [];
        }

        try {
            $noticeIds = DB::table(TableName::resolve(self::UPDATE_NOTICE_DISMISSALS_TABLE))
                ->where('user_id', $userId)
                ->where(function (QueryBuilder $query): void {
                    $query
                        ->whereNull('dismissed_until')
                        ->orWhere('dismissed_until', '>', now());
                })
                ->pluck('notice_id')
                ->filter(fn (mixed $noticeId): bool => is_string($noticeId) && $noticeId !== '')
                ->mapWithKeys(fn (string $noticeId): array => [$noticeId => true])
                ->all();
        } catch (Throwable) {
            $noticeIds = [];
        }

        /** @var array<string, true> $noticeIds */
        return $this->dismissedNoticeIds = $noticeIds;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findNotice(string $noticeId): ?array
    {
        $snapshot = $this->latestAdvisorySnapshot();

        if (! $snapshot instanceof UpgradeAdvisorySnapshotData) {
            return null;
        }

        $notices = collect($snapshot->advisories)
            ->merge($snapshot->updates);

        $notice = $notices->first(fn (array $notice): bool => $this->noticeId($notice) === $noticeId);

        return is_array($notice) ? $notice : null;
    }

    /**
     * @param  Notice  $notice
     */
    private function isPersistentSecurityNotice(array $notice): bool
    {
        return $this->noticeData($notice)->isHighRiskSecurity();
    }

    /**
     * @param  Notice  $notice
     */
    private function noticeId(array $notice): string
    {
        return $this->noticeData($notice)->noticeId;
    }

    /**
     * @param  Notice  $notice
     */
    private function noticeData(array $notice): UpgradeNoticeData
    {
        return UpgradeNoticeData::fromPayload($notice);
    }
}
