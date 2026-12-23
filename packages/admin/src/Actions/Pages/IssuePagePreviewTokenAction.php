<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Core\Models\Page;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Issues a 30-minute signed URL that lets somebody who may edit a page preview it
 * without making it visible to the public. With $ownDraft it shows the page with the
 * changes the person opening it has not published yet; it never shows anybody else's.
 *
 * The signature includes the page id, the route name, and the expiry; the
 * route's controller validates it via the standard signed-route mechanism.
 *
 * @method static string run(Page $page, int $ttlMinutes = 30, ?int $languageId = null, bool $ownDraft = false)
 */
final class IssuePagePreviewTokenAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $page, int $ttlMinutes = 30, ?int $languageId = null, bool $ownDraft = false): string
    {
        if ($languageId !== null && (ResolvePageJourneyLanguageAction::run($page->site_id, $languageId) === null
            || ! $page->translations()->where('language_id', $languageId)->exists())) {
            throw ValidationException::withMessages(['language_id' => __('capell-admin::page_journey.missing_translation')]);
        }

        return URL::temporarySignedRoute(
            'capell.admin.preview-page',
            now()->addMinutes(max(1, $ttlMinutes)),
            array_filter(['page' => $page->getKey(), 'language_id' => $languageId, 'draft' => $ownDraft ? 1 : null], fn (mixed $value): bool => $value !== null),
        );
    }
}
