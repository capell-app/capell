<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Themes;

use Capell\Admin\Data\Themes\ThemeChangeNoteData;

/**
 * Tells somebody what a change of theme does to their pages, before they change it.
 *
 * The Themes screen shows the notes in the window that asks whether to switch. A note about something that stays that
 * way also stands under the theme in use.
 */
interface ThemeChangeNoteProvider
{
    public const string TAG = 'capell.admin.theme-change-note-provider';

    /**
     * @param  string  $themeKey  The theme the websites get, or have
     * @param  list<int>  $siteIds  Websites the person may see
     * @return list<ThemeChangeNoteData>
     */
    public function themeChangeNotes(string $themeKey, array $siteIds): array;
}
