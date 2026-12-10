<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Search;

use Capell\Admin\Actions\Navigation\BuildSettingsHubAction;
use Capell\Admin\Data\Search\AdminSearchEntryData;
use Capell\Admin\Filament\Pages\SettingsPage;
use Filament\Facades\Filament;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Lists the settings the person can open, for the admin search box: each tab of the
 * Settings screen, linked straight to that tab, and each package settings screen.
 * Packages appear here by registering a settings group or a package settings page.
 */
final class BuildSettingsSearchEntriesAction
{
    use AsFake;
    use AsObject;

    /** @return list<AdminSearchEntryData> */
    public function handle(): array
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null) {
            return [];
        }

        $settingsWord = (string) __('capell-admin::palette.search_settings');
        $entries = [];

        if (in_array(SettingsPage::class, $panel->getPages(), true) && SettingsPage::canAccess()) {
            foreach (SettingsPage::tabLabels() as $tab => $label) {
                $entries[] = new AdminSearchEntryData(
                    label: $label,
                    url: SettingsPage::getUrl(['tab' => $tab]),
                    keywords: [$settingsWord],
                );
            }
        }

        // One page at a time, so a package settings page that fails drops out instead of breaking the search box.
        foreach ($panel->getPages() as $pageClass) {
            try {
                $groups = BuildSettingsHubAction::run([$pageClass]);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            foreach ($groups as $group) {
                foreach ($group->entries as $entry) {
                    $entries[] = new AdminSearchEntryData(
                        label: $entry->label,
                        url: $entry->url,
                        description: $entry->description,
                        keywords: [$settingsWord],
                    );
                }
            }
        }

        return $entries;
    }
}
