<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Extensions;

use Capell\Admin\Actions\Extensions\BuildExtensionOperationsSummaryAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Data\Extensions\ExtensionOperationsSummaryData;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Override;

final class ExtensionStatsOverviewFilamentWidget extends StatsOverviewWidget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;

    /** Lets the admin stylesheet compact a tile on a phone, where three share a row and a label wraps rather than clips. */
    private const string TILE_CLASS = 'capell-extension-stat';

    /** @var list<string> */
    protected static array $rolesConfigKeys = [];

    protected static string $settingsKey = 'extensions.stats';

    protected ?string $heading = null;

    protected ?string $description = null;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /** @var int|array<string, int|null>|null */
    protected int|array|null $columns = [
        'default' => 1,
        'md' => 2,
    ];

    protected static ?int $sort = 19;

    /** The page already builds the summary for its table, so there is nothing to defer. */
    protected static bool $isLazy = false;

    #[Override]
    protected function getStats(): array
    {
        $summary = BuildExtensionOperationsSummaryAction::run();

        // The tabs already count installed and not-installed extensions, so
        // only what needs the owner to act earns a card, and only when it does.
        return array_values(array_filter([
            $summary->needsAttentionCount > 0 ? $this->needsAttentionStat($summary) : null,
            $summary->updatesCount > 0 ? $this->updatesStat($summary) : null,
        ]));
    }

    private function needsAttentionStat(ExtensionOperationsSummaryData $summary): Stat
    {
        return Stat::make(__('capell-admin::generic.extension_operations_tab_needs_attention'), (string) $summary->needsAttentionCount)
            ->extraAttributes(['class' => self::TILE_CLASS])
            ->icon('heroicon-o-exclamation-triangle')
            ->description(trans_choice('capell-admin::generic.extension_stats.needs_attention', $summary->needsAttentionCount, ['count' => $summary->needsAttentionCount]))
            ->descriptionIcon($summary->needsAttentionCount > 0 ? 'heroicon-m-exclamation-circle' : 'heroicon-m-check-circle')
            ->color($summary->needsAttentionCount > 0 ? 'warning' : 'success');
    }

    private function updatesStat(ExtensionOperationsSummaryData $summary): Stat
    {
        return Stat::make(__('capell-admin::generic.extension_operations_tab_updates'), (string) $summary->updatesCount)
            ->extraAttributes(['class' => self::TILE_CLASS])
            ->icon('heroicon-o-arrow-path')
            ->description(trans_choice('capell-admin::generic.extension_stats.updates', $summary->updatesCount, ['count' => $summary->updatesCount]))
            ->descriptionIcon($summary->updatesCount > 0 ? 'heroicon-m-arrow-up-circle' : 'heroicon-m-check-circle')
            ->color($summary->updatesCount > 0 ? 'warning' : 'success');
    }
}
