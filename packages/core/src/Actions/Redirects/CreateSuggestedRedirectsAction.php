<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Redirects;

use Capell\Core\Data\Redirects\CreateSuggestedRedirectsResultData;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\PageUrl;
use Illuminate\Support\Facades\DB;

/**
 * Creates permanent (301) manual redirects from missing addresses to the pages chosen for them,
 * in one transaction, and reports each address it left alone with the reason.
 *
 * Each redirect passes {@see ValidateRedirectAction} against the redirects already saved,
 * including the ones created earlier in the same call, so two suggestions cannot form a loop.
 * An address is skipped when validation fails, when its destination is itself a redirect (a
 * chain), when another redirect already sends visitors to it (it would extend that redirect into
 * a chain), or when the address already has an entry, enabled or not, which the editor manages
 * in the redirects list instead.
 */
final readonly class CreateSuggestedRedirectsAction
{
    /**
     * @param  list<array{site_id: int, language_id: int, url: string, target_url: string}>  $redirects
     */
    public function execute(array $redirects): CreateSuggestedRedirectsResultData
    {
        $created = [];
        $skipped = [];

        DB::transaction(function () use ($redirects, &$created, &$skipped): void {
            foreach ($redirects as $redirect) {
                $reason = $this->refusal($redirect);

                if ($reason !== null) {
                    $skipped[] = ['url' => $redirect['url'], 'reason' => $reason];

                    continue;
                }

                PageUrl::query()->create([
                    'site_id' => $redirect['site_id'],
                    'language_id' => $redirect['language_id'],
                    'url' => $redirect['url'],
                    'target_url' => $redirect['target_url'],
                    'type' => UrlTypeEnum::Redirect,
                    'status_code' => RedirectStatusCodeEnum::Permanent,
                    'is_manual' => true,
                    'status' => true,
                ]);

                $created[] = $redirect['url'];
            }
        });

        if ($created !== []) {
            ListRedirectSuggestionsAction::forget();
        }

        return new CreateSuggestedRedirectsResultData($created, $skipped);
    }

    /**
     * @param  array{site_id: int, language_id: int, url: string, target_url: string}  $redirect
     */
    private function refusal(array $redirect): ?string
    {
        $existing = PageUrl::query()
            ->where('site_id', $redirect['site_id'])
            ->where('language_id', $redirect['language_id'])
            ->where('url', $redirect['url'])
            ->exists();

        if ($existing) {
            return (string) __('capell::redirect_suggestions.skipped_address_in_use');
        }

        $result = ValidateRedirectAction::run(
            sourceUrl: $redirect['url'],
            targetUrl: $redirect['target_url'],
            siteId: $redirect['site_id'],
            languageId: $redirect['language_id'],
            statusCode: RedirectStatusCodeEnum::Permanent->value,
        );

        if ($result['errors'] !== []) {
            return $result['errors'][0];
        }

        $targetIsRedirect = PageUrl::query()
            ->where('site_id', $redirect['site_id'])
            ->where('language_id', $redirect['language_id'])
            ->where('url', $redirect['target_url'])
            ->activeRedirects()
            ->exists();

        if ($targetIsRedirect) {
            return (string) __('capell::redirect_suggestions.skipped_target_is_redirect');
        }

        $pointedAt = PageUrl::query()
            ->where('site_id', $redirect['site_id'])
            ->where('language_id', $redirect['language_id'])
            ->where('target_url', $redirect['url'])
            ->activeRedirects()
            ->exists();

        return $pointedAt ? (string) __('capell::redirect_suggestions.skipped_would_chain') : null;
    }
}
