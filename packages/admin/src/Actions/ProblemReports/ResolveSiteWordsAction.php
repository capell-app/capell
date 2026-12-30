<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\ProblemReports;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Support\Embedded\CapellPeople;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The words of a text that this installation knows as its own: names of sites, titles of pages, names of
 * people with an account, and the application's name.
 *
 * @method static list<string> run(string $text)
 */
final class ResolveSiteWordsAction
{
    use AsFake;
    use AsObject;

    /** Titles shorter than this are hidden in ordinary words far more often than they are meant. */
    private const int SHORTEST = 3;

    private const int LIMIT = 500;

    /** Account names every installation has: they name nobody, and a report about the admin needs the word. */
    private const array ROLE_WORDS = ['admin', 'administrator', 'editor', 'super', 'test', 'user', 'benutzer', 'demo', 'capell'];

    /** @return list<string> */
    public function handle(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        // Every site the person works on, not only the one selected: they may write about any of them.
        $access = SiteAccess::forActor(auth()->user(), acrossAssignedSites: true);

        $words = [
            (string) config('app.name'),
            ...$this->contained($access->query(Site::class), 'name', $text),
            ...$this->contained($access->query(Translation::class), 'title', $text),
            ...$this->peopleNamedIn($text, $access),
        ];

        return array_values(array_unique(array_filter(
            $words,
            static fn (string $word): bool => mb_strlen(trim($word)) >= self::SHORTEST && ! in_array(mb_strtolower(trim($word)), [...self::ROLE_WORDS, 'laravel'], true),
        )));
    }

    /**
     * Compared here and not in the database: every database names this search differently, and some of them
     * only lower plain letters, so "über uns" would not be found as "Über uns".
     *
     * @param  Builder<covariant Model>  $query
     * @return list<string>
     */
    private function contained(Builder $query, string $column, string $text): array
    {
        $text = mb_strtolower($text);
        $found = [];

        foreach ($query->toBase()->select($column)->distinct()->cursor() as $row) {
            $word = $row->{$column} ?? null;
            if (! is_string($word)) {
                continue;
            }

            if (mb_strlen(trim($word)) < self::SHORTEST) {
                continue;
            }

            if (! str_contains($text, mb_strtolower($word))) {
                continue;
            }

            $found[] = $word;

            if (count($found) === self::LIMIT) {
                break;
            }
        }

        return $found;
    }

    /**
     * First names and surnames on their own count too, so it asks for accounts by the words of the text.
     *
     * @return list<string>
     */
    private function peopleNamedIn(string $text, SiteAccess $access): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return [];
        }

        preg_match_all('~\p{Lu}[\p{L}\'’-]{2,}~u', $text, $matches);
        $words = array_values(array_unique($matches[0]));
        $found = [];

        if ($words === []) {
            return [];
        }

        $siteIds = $access->allowedSiteIds();
        $accounts = $siteIds === null ? null : [$actor->getKey(), ...$this->holders($actor, $siteIds)];

        foreach (array_chunk(array_slice($words, 0, self::LIMIT), 50) as $chunk) {
            $people = $actor->newQuery();
            $names = $people
                ->when($accounts !== null, static fn (Builder $query): Builder => $query->whereKey($accounts))
                ->where(static function ($query) use ($chunk): void {
                    foreach ($chunk as $word) {
                        $query->orWhere('name', $word)
                            ->orWhereLike('name', $word . ' %')
                            ->orWhereLike('name', '% ' . $word)
                            ->orWhereLike('name', '% ' . $word . ' %');
                    }
                })
                ->limit(self::LIMIT)
                ->pluck('name');

            $parts = preg_split('~\s+~u', $names->implode(' ')) ?: [];
            $found = [...$found, ...array_uintersect($chunk, $parts, strcasecmp(...))];
        }

        return array_values($found);
    }

    /**
     * Who works on these sites, the people with a role on every site among them. The role everybody signs in
     * with is left out, so only the people of these sites count.
     *
     * @param  list<int>  $siteIds
     * @return list<int|string>
     */
    private function holders(User $actor, array $siteIds): array
    {
        if (InstallMode::isEmbedded()) {
            return array_values(array_unique(array_merge(...array_map(
                static fn (int $siteId): array => CapellPeople::holding(siteId: $siteId)->modelKeys(),
                $siteIds,
            ))));
        }

        $pivot = config()->string('permission.table_names.model_has_roles', 'model_has_roles');
        $roles = config()->string('permission.table_names.roles', 'roles');
        $team = $pivot . '.' . config()->string('permission.column_names.team_foreign_key', 'team_id');
        $person = $pivot . '.' . config()->string('permission.column_names.model_morph_key', 'model_id');

        // Read from the table: the roles relation only sees the selected site.
        $held = DB::table($pivot);

        return array_values($held
            ->join($roles, $roles . '.id', '=', $pivot . '.role_id')
            ->whereIn($pivot . '.model_type', array_values(array_unique([$actor::class, $actor->getMorphClass()])))
            ->where(static fn (QueryBuilder $where): QueryBuilder => $where
                ->whereIn($team, $siteIds)
                ->orWhere(static fn (QueryBuilder $everywhere): QueryBuilder => $everywhere
                    ->whereNull($team)
                    ->where($roles . '.name', '!=', Utils::getPanelUserRoleName())))
            ->distinct()
            ->pluck($person)
            ->all());
    }
}
