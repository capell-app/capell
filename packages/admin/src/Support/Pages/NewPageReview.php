<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Admin\Actions\Pages\ResolvePageCreationSiteAction;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Throwable;

/**
 * Whether a page someone is about to create would need review before visitors see it.
 *
 * Creating a page and publishing it in one step is a publication, so when a package can
 * stage page edits for review (see {@see PageReviewGuard}) a person who may not publish
 * the new page saves it as a draft instead. Without such a package nothing changes.
 */
final class NewPageReview
{
    /**
     * @param  array<string, mixed>  $data  the create form's data; site and page type are read from it
     * @param  class-string<Page>  $model
     */
    public static function required(?Authenticatable $actor, array $data = [], string $model = Page::class): bool
    {
        if (PageReviewGuard::handler() === null) {
            return false;
        }

        try {
            $page = new $model;
            $page->forceFill([
                'site_id' => self::key($data['site_id'] ?? null) ?? ResolvePageCreationSiteAction::run()?->getKey(),
                'blueprint_id' => self::key($data['blueprint_id'] ?? null) ?? Page::getDefaultType(null)?->getKey(),
                'visible_from' => null,
                'visible_until' => null,
            ]);

            return PageReviewGuard::requiresReview($actor, $page);
        } catch (Throwable) {
            // A page that cannot be judged yet (no page type, say) is kept a draft rather than published.
            return true;
        }
    }

    private static function key(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
