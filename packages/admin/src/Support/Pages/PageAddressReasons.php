<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Admin\Data\RecordStateData;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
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

    /** @var array<int, bool> whether a site has a domain that works, by its id */
    private array $hasDomain = [];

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

            if ($site instanceof Site && ! array_key_exists($site->id, $this->hasDomain)) {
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

        if ($addresses->contains('status', true)) {
            return ($this->hasDomain[$page->getAttribute('site_id')] ?? true)
                ? null
                : $this->reason('no_domain');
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
            ? $addresses->filter(static fn (mixed $address): bool => $address instanceof PageUrl)->values()
            : new Collection;
    }

    /** @param  array<int, Site>  $sites */
    private function readDomains(array $sites): void
    {
        new Collection($sites)->loadMissing('siteDomains');

        foreach ($sites as $id => $site) {
            $this->hasDomain[$id] = $site->siteDomains->contains('status', true);
        }
    }

    /** @param  array<int, PageUrl>  $off */
    private function readTaken(array $off): void
    {
        if ($off === []) {
            return;
        }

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
            'taken',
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
     * @param  'answered'|'no_domain'|'none'|'off'|'taken'  $key
     * @param  array<string, mixed>  $words
     */
    private function reason(string $key, array $words = [], ?string $url = null): RecordStateData
    {
        [$label, $help] = match ($key) {
            'answered' => [__('capell-admin::table.page_address_answered', $words), __('capell-admin::table.page_address_answered_help', $words)],
            'no_domain' => [__('capell-admin::table.page_address_no_domain', $words), __('capell-admin::table.page_address_no_domain_help', $words)],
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
