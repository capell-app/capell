<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Admin\Data\RecordStateData;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Why visitors cannot open a page, in words that say what to do. Lists give it their pages first, so that no row asks
 * the database for itself.
 */
final class PageAddressReasons
{
    /** @var array<int, PageUrl|null> the address of another page that answers in place of a switched-off one, by the id of that one */
    private array $takenBy = [];

    /** @var array<int, list<int|null>> the languages a site has a working domain for, by its id; null stands for every language */
    private array $domainLanguages = [];

    /**
     * Reads what the reasons need once for all pages of a list, after the list was read.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function readWith(Builder $query): Builder
    {
        $query->afterQuery(static function (mixed $pages): void {
            if ($pages instanceof Collection) {
                resolve(self::class)->prepare($pages);
            }
        });

        return $query;
    }

    /** @param  iterable<array-key, mixed>  $pages */
    public function prepare(iterable $pages): void
    {
        $sites = [];
        $off = [];

        foreach ($pages as $page) {
            if (! $page instanceof Model) {
                continue;
            }

            if (! $page instanceof Pageable) {
                continue;
            }

            if (! $page->relationLoaded('pageUrls')) {
                continue;
            }

            $addresses = $this->addressesOf($page);
            // Another model that is a page may have no site to ask for.
            $site = $page instanceof Page || $page->relationLoaded('site') ? $page->getRelationValue('site') : null;

            if ($site instanceof Site && ! array_key_exists($site->id, $this->domainLanguages)) {
                $sites[$site->id] = $site;
            }

            if ($addresses->doesntContain('status', true)) {
                foreach ($addresses as $address) {
                    if (! array_key_exists($address->id, $this->takenBy)) {
                        $off[$address->id] = $address;
                    }
                }
            }
        }

        $this->readDomains($sites);
        $this->readTaken($off);
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>  $page
     */
    public function of(Model&Pageable $page): ?RecordStateData
    {
        $page->loadMissing('pageUrls');
        $this->prepare([$page]);
        $addresses = $this->addressesOf($page);

        $on = $addresses->where('status', true);

        if ($on->isNotEmpty()) {
            if ($on->contains($this->hasDomain(...))) {
                return null;
            }

            return ($this->domainLanguages[$on->firstOrFail()->site_id] ?? []) === []
                ? $this->reason('no_domain')
                : $this->reason('no_language_domain');
        }

        if ($addresses->isEmpty()) {
            return $this->reason('none');
        }

        foreach ($addresses as $address) {
            $other = $this->takenBy[$address->id] ?? null;

            if ($other instanceof PageUrl) {
                return $this->takenByPage($address, $other);
            }
        }

        $answered = $addresses->first(fn (PageUrl $address): bool => $this->isAnsweredByTheApplication($address));

        return $answered instanceof PageUrl
            ? $this->reason('answered', ['address' => $answered->url])
            : $this->reason('off', ['address' => $addresses->firstOrFail()->url]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>  $page
     * @return Collection<int, PageUrl>
     */
    private function addressesOf(Model&Pageable $page): Collection
    {
        $addresses = $page->getRelation('pageUrls');

        return $addresses instanceof Collection
            // An old address only leads on to one of these, so it opens nothing by itself.
            ? $addresses->filter(static fn (mixed $address): bool => $address instanceof PageUrl && ! $address->isRedirect())->values()
            : new Collection;
    }

    /** An address opens only on a domain for its own language. What was not read is not held against it. */
    private function hasDomain(PageUrl $address): bool
    {
        $languages = $this->domainLanguages[$address->site_id] ?? null;

        return $languages === null || in_array(null, $languages, true) || in_array($address->language_id, $languages, true);
    }

    /** @param  array<int, Site>  $sites */
    private function readDomains(array $sites): void
    {
        new Collection($sites)->loadMissing('siteDomains');

        foreach ($sites as $id => $site) {
            $this->domainLanguages[$id] = array_values($site->siteDomains->where('status', true)
                ->map(static fn (SiteDomain $domain): ?int => $domain->language_id)
                ->all());
        }
    }

    /** @param  array<int, PageUrl>  $off */
    private function readTaken(array $off): void
    {
        if ($off === []) {
            return;
        }

        // The full address is asked of the application's own screens.
        new Collection($off)->loadMissing('siteDomain');

        $answering = SiteAccess::current()->query(PageUrl::class)
            ->with('pageable')
            ->whereIn('url', array_values(array_unique(array_map(static fn (PageUrl $address): string => $address->url, $off))))
            ->whereIn('site_id', array_values(array_unique(array_map(static fn (PageUrl $address): int => $address->site_id, $off))))
            ->where('status', true)
            ->get();

        foreach ($off as $id => $address) {
            $this->takenBy[$id] = $answering->first(static fn (PageUrl $other): bool => $other->site_id === $address->site_id
                && $other->language_id === $address->language_id
                && Str::lower($other->url) === Str::lower($address->url));
        }
    }

    private function takenByPage(PageUrl $address, PageUrl $other): RecordStateData
    {
        $page = $other->isRedirect() ? null : $other->pageable;
        $name = $page instanceof Model ? $page->getAttribute('name') : null;

        return $this->reason(
            $page instanceof Publishable && ! VisitorAccess::isPublished($page) ? 'held' : 'taken',
            ['address' => $address->url, 'page' => is_string($name) && $name !== '' ? $name : __('capell-admin::table.page_address_another_page')],
            $page instanceof Page && Gate::allows('update', $page) ? GetEditPageResourceUrlAction::run($page) : null,
        );
    }

    /** A screen that the application itself answers with, so visitors do reach something there. */
    private function isAnsweredByTheApplication(PageUrl $address): bool
    {
        try {
            $route = Route::getRoutes()->match(Request::create(PageUrlPresenter::fullUrl($address) ?? $address->url));
        } catch (HttpExceptionInterface) {
            return false;
        }

        return ! $route->isFallback && ! str_starts_with((string) $route->getName(), 'capell-frontend.');
    }

    /**
     * @param  'answered'|'held'|'no_domain'|'no_language_domain'|'none'|'off'|'taken'  $key
     * @param  array<string, mixed>  $words
     */
    private function reason(string $key, array $words = [], ?string $url = null): RecordStateData
    {
        [$label, $help] = match ($key) {
            'answered' => [__('capell-admin::table.page_address_answered', $words), __('capell-admin::table.page_address_answered_help', $words)],
            'held' => [__('capell-admin::table.page_address_taken', $words), __('capell-admin::table.page_address_held_help', $words)],
            'no_domain' => [__('capell-admin::table.page_address_no_domain', $words), __('capell-admin::table.page_address_no_domain_help', $words)],
            'no_language_domain' => [__('capell-admin::table.page_address_no_language_domain', $words), __('capell-admin::table.page_address_no_language_domain_help', $words)],
            'none' => [__('capell-admin::table.page_address_none', $words), __('capell-admin::table.page_address_none_help', $words)],
            'off' => [__('capell-admin::table.page_address_off', $words), __('capell-admin::table.page_address_off_help', $words)],
            'taken' => [__('capell-admin::table.page_address_taken', $words), __('capell-admin::table.page_address_taken_help', $words)],
        };

        return new RecordStateData(
            key: 'no_active_url',
            label: (string) $label,
            description: (string) $help,
            color: 'danger',
            icon: Heroicon::OutlinedEyeSlash,
            priority: 10,
            url: $url,
        );
    }
}
