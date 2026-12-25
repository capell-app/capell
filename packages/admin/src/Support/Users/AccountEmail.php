<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Actions\Users\ResolveAdminLocaleForUserAction;
use Capell\Admin\Support\Locale\SiteOwnLocale;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * What an email about someone's account calls the place they work, and the language it is in.
 */
final class AccountEmail
{
    /** Longer lists are counted, so a subject line stays readable. */
    private const int MOST_SITES_NAMED = 3;

    /**
     * A model with its own locale preference keeps it; otherwise the admin language the person chose, or the
     * site's own when they chose none. Never the language in use now: that is the sender's.
     */
    public static function locale(Model $user): string
    {
        $preferred = $user instanceof HasLocalePreference ? $user->preferredLocale() : null;

        return $preferred ?? ResolveAdminLocaleForUserAction::run($user, resolve(SiteOwnLocale::class)->locale);
    }

    /**
     * The sites this person works on, by name: "Alpha", "Alpha and Beta", "Alpha, Beta and
     * 3 more sites". With no site yet, the address the email's button opens.
     */
    public static function siteName(Authenticatable $user, string $url): string
    {
        $locale = self::locale($user);

        /** @var list<string> $names */
        $names = self::sites($user)
            ->pluck('name')
            ->map(static fn (mixed $name): string => (string) $name)
            ->all();

        if ($names === []) {
            return (string) (parse_url($url, PHP_URL_HOST) ?: $url);
        }

        if (count($names) > self::MOST_SITES_NAMED) {
            $named = array_slice($names, 0, self::MOST_SITES_NAMED - 1);

            return (string) __('capell-admin::account_emails.sites_and_more', [
                'sites' => implode(', ', $named),
                'count' => count($names) - count($named),
            ], $locale);
        }

        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names) . __('capell-admin::site_permissions.and', [], $locale) . $last;
    }

    /** The address of the first of those sites that has one, or null: the email then leads where its button does. */
    public static function siteUrl(Authenticatable $user): ?string
    {
        return self::sites($user)->with('defaultDomain')->get()
            ->map(static fn (Site $site): ?string => $site->defaultDomain?->full_url)
            ->first(static fn (?string $url): bool => $url !== null);
    }

    /** @return Builder<Site> */
    private static function sites(Authenticatable $user): Builder
    {
        return SiteAccess::forActor($user, acrossAssignedSites: true)->query(Site::class)->orderBy('name');
    }
}
