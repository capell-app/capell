<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Redirects;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

class CreateAutomaticRedirectAction
{
    use AsFake;
    use AsObject;

    /**
     * @template TDeclaringModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Pageable<TDeclaringModel>  $page
     */
    public function handle(Pageable $page, Language $language, string $oldUrl, string $currentUrl): bool
    {
        if ($oldUrl === $currentUrl) {
            return false;
        }

        $this->pointEarlierRedirectsAt($page, $language, $currentUrl);

        if ($this->hasManualRedirect($page, $language, $oldUrl)) {
            return false;
        }

        if ($this->hasConflictingActiveSource($page, $language, $oldUrl)) {
            return false;
        }

        $page->pageUrls()->updateOrCreate(
            [
                'language_id' => $language->getKey(),
                'site_id' => $page->site_id,
                'url' => $oldUrl,
                'type' => UrlTypeEnum::Redirect,
                'is_manual' => false,
            ],
            [
                'status' => true,
                'status_code' => $this->configuredStatusCode(),
                'target_url' => $currentUrl,
            ],
        );

        return true;
    }

    /**
     * An address the page had before the last one still points at the last one, which would send a visitor twice. And
     * where the page goes back to an address it had, the redirect from that address would lead away from itself.
     *
     * @template TDeclaringModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Pageable<TDeclaringModel>  $page
     */
    private function pointEarlierRedirectsAt(Pageable $page, Language $language, string $currentUrl): void
    {
        $redirects = $page->pageUrls()
            ->where('language_id', $language->getKey())
            ->where('site_id', $page->site_id)
            ->autoRedirects()
            ->whereNotNull('target_url')
            ->get();

        foreach ($redirects as $redirect) {
            if (! $redirect instanceof PageUrl) {
                continue;
            }

            // The loaded page spares the observer looking it up for each one.
            $redirect->setRelation('page', $page);

            // Older data can hold one address twice. The page that has it now keeps it, and this rename goes on.
            if ($redirect->url === $currentUrl || ($redirect->status && $this->hasConflictingActiveSource($page, $language, $redirect->url))) {
                $redirect->delete();
            } else {
                $redirect->update(['target_url' => $currentUrl]);
            }
        }
    }

    private function configuredStatusCode(): RedirectStatusCodeEnum
    {
        $statusCode = config('capell-redirects.auto_redirects.status_code', RedirectStatusCodeEnum::Permanent->value);

        return RedirectStatusCodeEnum::tryFrom($statusCode) ?? RedirectStatusCodeEnum::Permanent;
    }

    /**
     * @template TDeclaringModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Pageable<TDeclaringModel>  $page
     */
    private function hasManualRedirect(Pageable $page, Language $language, string $oldUrl): bool
    {
        return PageUrl::query()
            ->where('language_id', $language->getKey())
            ->where('site_id', $page->site_id)
            ->where('url', $oldUrl)
            ->redirects()
            ->where('is_manual', true)
            ->exists();
    }

    /**
     * @template TDeclaringModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Pageable<TDeclaringModel>  $page
     */
    private function hasConflictingActiveSource(Pageable $page, Language $language, string $oldUrl): bool
    {
        return PageUrl::query()
            ->where('language_id', $language->getKey())
            ->where('site_id', $page->site_id)
            ->where('url', $oldUrl)
            ->enabled()
            ->where(function (Builder $query) use ($page): void {
                $query
                    ->whereNull('type')
                    ->orWhere('type', '!=', UrlTypeEnum::Redirect)
                    ->orWhere('is_manual', true)
                    ->orWhere('pageable_type', '!=', $page->getMorphClass())
                    ->orWhere('pageable_id', '!=', $page->getKey());
            })
            ->exists();
    }
}
