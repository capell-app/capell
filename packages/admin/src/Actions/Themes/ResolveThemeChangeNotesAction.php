<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Admin\Contracts\Themes\ThemeChangeNoteProvider;
use Capell\Admin\Data\Themes\ThemeChangeNoteData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * What the installed packages say about these websites getting, or having, this theme.
 *
 * @method static list<ThemeChangeNoteData> run(string $themeKey, list<int> $siteIds)
 */
final class ResolveThemeChangeNotesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<int>  $siteIds
     * @return list<ThemeChangeNoteData>
     */
    public function handle(string $themeKey, array $siteIds): array
    {
        if ($themeKey === '' || $siteIds === []) {
            return [];
        }

        $notes = [];

        foreach (app()->tagged(ThemeChangeNoteProvider::TAG) as $provider) {
            if (! $provider instanceof ThemeChangeNoteProvider) {
                continue;
            }

            try {
                $notes = [...$notes, ...$provider->themeChangeNotes($themeKey, $siteIds)];
            } catch (Throwable $throwable) {
                // A note is a help. Without it the theme can still be changed.
                report($throwable);
            }
        }

        return $notes;
    }
}
