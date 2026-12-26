<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Upgrade;

/**
 * The one Composer command to show for an update. Capell's own packages move together: a command that names one of
 * them, or an extension of another maker that needs a newer Capell, changes nothing on its own and says nothing.
 */
final class ComposerUpdateCommand
{
    /** @param  list<string>  $packages */
    public static function for(array $packages): string
    {
        $others = array_slice(self::packages($packages), 1);

        return implode(' ', ["composer update 'capell-app/*'", ...$others, '--with-all-dependencies']);
    }

    /**
     * What to name to Composer so that everything moves together.
     *
     * @param  list<string>  $packages
     * @return non-empty-list<string>
     */
    public static function packages(array $packages): array
    {
        $names = ['capell-app/*'];

        foreach ($packages as $package) {
            // The command is there to be pasted into a shell, and a name can come from outside the site.
            if (preg_match('/^[a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*$/iD', $package) !== 1) {
                continue;
            }

            if (! str_starts_with(strtolower($package), 'capell-app/')) {
                $names[] = $package;
            }
        }

        return $names;
    }
}
