<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\ProblemReports;

use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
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

        $words = [
            (string) config('app.name'),
            ...$this->contained(SiteAccess::current()->query(Site::class), 'name', $text),
            ...$this->contained(SiteAccess::current()->query(Translation::class), 'title', $text),
            ...$this->peopleNamedIn($text),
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
    private function peopleNamedIn(string $text): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return [];
        }

        preg_match_all('~\p{Lu}[\p{L}\'’-]{2,}~u', $text, $matches);
        $words = array_values(array_unique($matches[0]));
        $found = [];

        foreach (array_chunk(array_slice($words, 0, self::LIMIT), 50) as $chunk) {
            $names = SiteUserVisibility::attachableQuery($actor::class, $actor)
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
}
