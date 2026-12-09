<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Extensions;

use Capell\Admin\Actions\Extensions\BuildExtensionOperationsSummaryAction;
use Capell\Admin\Actions\Extensions\FilterExtensionManagementEntriesAction;
use Capell\Admin\Actions\ListExtensionManagementEntriesAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Data\ExtensionManagementEntryData;
use Capell\Admin\Data\Extensions\ExtensionOperationsSummaryData;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Livewire\Attributes\Locked;
use Override;

/**
 * The tiles above the Extensions list: Installed, Available and Update available, each a
 * link that filters the list (the page's `tab` query value), plus Needs attention when
 * something does. The active tile links back to the whole list.
 *
 * The admin list kit has no selected-tile state, so the active tile is marked with
 * `aria-current` and says in its description that the list below shows it.
 */
final class ExtensionStatsOverviewFilamentWidget extends StatsOverviewWidget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;

    /** The list states a tile can select, keyed by the page's `tab` value. */
    public const array FILTER_TILES = ['installed', 'uninstalled', 'updates'];

    /** Lets the admin stylesheet compact a tile on a phone. */
    private const string TILE_CLASS = 'capell-extension-stat';

    #[Locked]
    public ?string $activeTab = null;

    /**
     * Each filter tile's count, passed in by the Extensions page from the entries it lists,
     * so the list is built once per render. Counted here only when the page did not pass them.
     *
     * @var array<string, int>|null
     */
    #[Locked]
    public ?array $tileCounts = null;

    /** @var list<string> */
    protected static array $rolesConfigKeys = [];

    protected static string $settingsKey = 'extensions.stats';

    protected ?string $heading = null;

    protected ?string $description = null;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 19;

    /** The page already builds the summary for its table, so there is nothing to defer. */
    protected static bool $isLazy = false;

    /**
     * Each filter tile's count over the given entries, keyed by the page's `tab` value.
     *
     * @param  list<ExtensionManagementEntryData>  $entries
     * @return array<string, int>
     */
    public static function countTiles(array $entries): array
    {
        return array_combine(self::FILTER_TILES, array_map(
            static fn (string $status): int => count(FilterExtensionManagementEntriesAction::run(entries: $entries, installedStatus: $status)),
            self::FILTER_TILES,
        ));
    }

    public function mount(): void
    {
        $tab = $this->activeTab ?? request()->query('tab');

        $this->activeTab = is_string($tab) && in_array($tab, self::FILTER_TILES, true) ? $tab : null;
    }

    #[Override]
    protected function getStats(): array
    {
        $summary = BuildExtensionOperationsSummaryAction::run();
        $counts = $this->tileCounts ?? self::countTiles(ListExtensionManagementEntriesAction::run());
        $count = static fn (string $status): int => $counts[$status] ?? 0;

        return array_values(array_filter([
            $summary->needsAttentionCount > 0 ? $this->needsAttentionStat($summary) : null,
            $this->filterStat('installed', __('capell-admin::generic.extension_tiles.installed'), $count('installed'), 'heroicon-o-check-circle', 'success', 'capell-admin::generic.extension_stats.installed'),
            $this->filterStat('uninstalled', __('capell-admin::generic.extension_tiles.available'), $count('uninstalled'), 'heroicon-o-puzzle-piece', 'primary', 'capell-admin::generic.extension_stats.available'),
            $this->filterStat('updates', __('capell-admin::generic.extension_tiles.updates'), $count('updates'), 'heroicon-o-arrow-path', 'warning', 'capell-admin::generic.extension_stats.updates'),
        ]));
    }

    /**
     * Two tiles a row on a phone, every tile on one row from tablet width.
     *
     * @return array<string, int|null>
     */
    #[Override]
    protected function getColumns(): array
    {
        return ['default' => 2, 'md' => max(1, count($this->getCachedStats()))];
    }

    private function filterStat(string $tab, string $label, int $value, string $icon, string $color, string $descriptionKey): Stat
    {
        $active = $this->activeTab === $tab;

        return Stat::make($label, number_format($value))
            ->extraAttributes([
                'class' => self::TILE_CLASS,
                'data-extension-tile' => $tab,
                'aria-current' => $active ? 'true' : false,
            ])
            ->icon($icon)
            ->description($active ? __('capell-admin::generic.extension_tiles.selected') : trans_choice($descriptionKey, $value, ['count' => $value]))
            ->descriptionIcon($active ? 'heroicon-m-check' : null)
            ->color($value > 0 ? $color : 'gray')
            ->url($active ? ExtensionsPage::getUrl() : ExtensionsPage::getUrl(['tab' => $tab]));
    }

    private function needsAttentionStat(ExtensionOperationsSummaryData $summary): Stat
    {
        return Stat::make(__('capell-admin::generic.extension_operations_tab_needs_attention'), (string) $summary->needsAttentionCount)
            ->extraAttributes(['class' => self::TILE_CLASS])
            ->icon('heroicon-o-exclamation-triangle')
            ->description(trans_choice('capell-admin::generic.extension_stats.needs_attention', $summary->needsAttentionCount, ['count' => $summary->needsAttentionCount]))
            ->descriptionIcon('heroicon-m-exclamation-circle')
            ->color('warning');
    }
}
