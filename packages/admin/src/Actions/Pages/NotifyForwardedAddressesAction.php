<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Support\Pages\VisitorAccess;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Events\PageUrlsRewritten;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\HasBeenLive;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Tells the editor that a page's old addresses already send people to the new one, and
 * hands back only the changes that still have no redirect, so nobody is asked to add one
 * that exists. A page that was never live needs none: nobody can have kept its address.
 */
final class NotifyForwardedAddressesAction
{
    use AsFake;
    use AsObject;

    public function handle(PageUrlsRewritten $rewrite): ?PageUrlsRewritten
    {
        if ($rewrite->urlChanges === []) {
            return $rewrite;
        }

        $missing = array_filter(
            $rewrite->urlChanges,
            fn (array $change, int $languageId): bool => ! $this->forwards($rewrite->page, $languageId, $change['old']),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($missing !== [] && ! $this->needsNoRedirect($rewrite)) {
            return new PageUrlsRewritten(
                page: $rewrite->page,
                urlChanges: $missing,
                descendantUrlChanges: $rewrite->descendantUrlChanges,
                automaticRedirectsAllowed: $rewrite->automaticRedirectsAllowed,
            );
        }

        $pagesUnder = count($rewrite->descendantUrlChanges);

        Notification::make('address-changed')
            ->success()
            // Nobody is sent to a page that visitors cannot open yet.
            ->title(VisitorAccess::isPublished($rewrite->page)
                ? __('capell-admin::page_address.changed')
                : __('capell-admin::page_address.changed_unpublished'))
            ->body($pagesUnder > 0 ? trans_choice('capell-admin::page_address.pages_under', $pagesUnder) : null)
            ->actions($missing === [] && RedirectResource::canAccess() ? [
                Action::make('redirects')
                    ->label(__('capell-admin::page_address.redirects'))
                    ->url(RedirectResource::getUrl('index'))
                    ->link(),
            ] : [])
            ->seconds(15)
            ->send();

        return null;
    }

    /** A page under it can be live, and then its old address still needs a redirect. */
    private function needsNoRedirect(PageUrlsRewritten $rewrite): bool
    {
        if (! $rewrite->page instanceof Model || HasBeenLive::check($rewrite->page)) {
            return false;
        }

        if ($rewrite->descendantUrlChanges === []) {
            return true;
        }

        $pagesUnder = SiteAccess::current()->query($rewrite->page::class)
            ->whereKey(array_keys($rewrite->descendantUrlChanges))
            ->get();

        if ($pagesUnder->count() !== count($rewrite->descendantUrlChanges)) {
            return false;
        }

        foreach ($pagesUnder as $under) {
            if ($this->lacksRedirect($under, $rewrite->descendantUrlChanges[$under->getKey()] ?? [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Model|Pageable<covariant Model>  $page
     * @param  array<int, array{old: string, new: string}>  $changes
     */
    private function lacksRedirect(Model|Pageable $page, array $changes): bool
    {
        if (! $page instanceof Model || ! $page instanceof Pageable || ! HasBeenLive::check($page)) {
            return false;
        }

        return array_any($changes, fn (array $change, int $languageId): bool => ! $this->forwards($page, $languageId, $change['old']));
    }

    /** @param Pageable<covariant Model> $page */
    private function forwards(Pageable $page, int $languageId, string $address): bool
    {
        return SiteAccess::current()->query(PageUrl::class)
            ->where('site_id', $page->site_id)
            ->where('language_id', $languageId)
            ->where('url', $address)
            ->enabled()
            ->redirects()
            ->exists();
    }
}
