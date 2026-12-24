<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Support\Pages\PagePreviewDrafts;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Puts a person's own unpublished changes on a page that is about to be rendered as their preview. The page is
 * changed in memory only: each translation becomes a copy that does not exist in the database.
 *
 * @method static void run(Model&Pageable<covariant Model> $page, Authenticatable $user)
 */
final class ApplyPagePreviewDraftAction
{
    use AsFake;
    use AsObject;

    /** @param  Model&Pageable<covariant Model>  $page */
    public function handle(Model&Pageable $page, Authenticatable $user): void
    {
        $draft = PagePreviewDrafts::of($page, $user);

        if ($draft === null) {
            return;
        }

        $page->forceFill(Arr::only($draft['page'], ['name', 'meta']));
        $this->useLayout($page, $user, $draft['page']['layout_id'] ?? null);

        $page->setRelation('translations', $page->translations->map(
            static function (Translation $translation) use ($draft): Translation {
                $fields = $draft['translations'][$translation->language_id] ?? null;

                if (! is_array($fields)) {
                    return $translation;
                }

                $copy = clone $translation;
                $copy->fill(Arr::only($fields, ['title', 'content', 'meta']));
                $copy->exists = false;

                return $copy;
            },
        ));
    }

    /**
     * The chosen layout came from the browser, so only one this person can use replaces the page's own.
     *
     * @param  Model&Pageable<covariant Model>  $page
     */
    private function useLayout(Model&Pageable $page, Authenticatable $user, mixed $layoutId): void
    {
        if (! is_numeric($layoutId) || (int) $layoutId === (int) $page->getAttribute('layout_id')) {
            return;
        }

        $layout = SiteAccess::forActor($user, acrossAssignedSites: true)->query(Layout::class)->with('theme')->find((int) $layoutId);

        if ($layout instanceof Layout) {
            $page->forceFill(['layout_id' => $layout->getKey()]);
            $page->setRelation('layout', $layout);
        }
    }
}
