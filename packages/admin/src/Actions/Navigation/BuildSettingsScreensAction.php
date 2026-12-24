<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Navigation;

use Capell\Admin\Actions\Search\BuildScreenSearchEntriesAction;
use Capell\Admin\Data\Navigation\SettingsHubEntryData;
use Capell\Admin\Data\Navigation\SettingsHubGroupData;
use Capell\Admin\Enums\SettingsSectionEnum;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\MenuScreens;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The screens the signed-in person reaches from the Settings screen instead of the sidebar, under
 * plain headings, each with one line saying what it is for.
 */
final class BuildSettingsScreensAction
{
    use AsFake;
    use AsObject;

    /** @return list<SettingsHubGroupData> */
    public function handle(): array
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if ($panel === null) {
            return [];
        }

        $entries = [];
        foreach (resolve(MenuScreens::class)->onSettingsScreen($panel) as [$section, $item]) {
            $entries[$section->value][] = $this->entry($item);
        }

        $groups = [];
        foreach (SettingsSectionEnum::cases() as $section) {
            if (isset($entries[$section->value])) {
                $groups[] = new SettingsHubGroupData(group: $section, entries: $entries[$section->value]);
            }
        }

        return $groups;
    }

    private function entry(NavigationItem $item): SettingsHubEntryData
    {
        return new SettingsHubEntryData(
            label: PlainLabel::from($item->getLabel()),
            url: (string) $item->getUrl(),
            description: BuildScreenSearchEntriesAction::make()->about($item->getKey()),
        );
    }
}
