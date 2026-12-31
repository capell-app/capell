<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Actions\IncrementNameAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Slug\SlugGenerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static Page run(Page $page, array<string, mixed> $data = [])
 */
class ReplicatePageAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Page $page, array $data = []): Page
    {
        // Cloning saves the page and registered relations before translations create their URLs.
        return $page->getConnection()->transaction(function () use ($page, $data): Page {
            $page->load('translations');

            $translations = [];
            if (isset($data['translations'])) {
                $translations = $data['translations'];
                unset($data['translations']);
            }

            $model = $page->fresh();
            throw_if($model === null, RuntimeException::class, 'Page could not be refreshed for replication.');

            // A form can carry more than the page: an extender's own choices stay out of the model.
            $model->fill(Arr::only($data, $model->getFillable()));
            $this->refuseSitesOutOfReach($model);

            // A copy of a live page would be live too, and nobody has read it yet, so it starts as a draft.
            // $model is an unsaved working copy, so the page itself is unchanged. A copy made inside an
            // open workspace is staged there and goes live with the workspace, so its dates are kept.
            if (! PageReviewGuard::stagesNewRecords()) {
                $model->visible_from = PagePublishSentinel::draftValue();
                $model->visible_until = null;
            }

            $replica = $model->duplicate();
            throw_if($replica === null, RuntimeException::class, 'Page could not be duplicated.');

            if ($model->isClean('name')) {
                $replica->name = $this->getPageName($model);
            }

            // Nested-set replication clears the parent; retain the form's requested URL context.
            $replica->parent_id = $model->parent_id;

            $replica->setAttribute('created_at', now());
            $replica->setAttribute('updated_at', now());

            $replica->save();

            if ($translations) {
                foreach ($translations as $translation) {
                    $replica->translations()->create($translation);
                }

                $replica->load('translations');
            }

            return $replica;
        });
    }

    /**
     * @return array{name: string, translations: array<string, array<string, mixed>>}
     */
    public function getDefaults(Page $page): array
    {
        $page->loadMissing('translations.language');
        $translations = [];

        $name = $this->getPageName($page);
        $number = (int) Str::of($name)->afterLast('(')->before(')')->toString();

        foreach ($page->translations->sortBy(fn (Translation $translation): int => $translation->language->default ? 0 : 1) as $translation) {
            $data = $translation->only($translation->getFillable());
            $base = $this->slugBase($page, $translation);
            $parentUrl = rtrim($page->getParentUrl($translation->language), '/');

            // The address carries the number of the name, unless somebody has that address already.
            for ($next = $number; $this->slugExists($page, $translation, $base . '-' . $next, $parentUrl . '/' . $base . '-' . $next); $next++);

            $data['meta'] = array_replace($translation->meta ?? [], ['slug' => $base . '-' . $next]);
            $translations['record-' . $translation->id] = $data;
        }

        return ['name' => $name, 'translations' => $translations];
    }

    /** Whoever copies may only put the copy on a site, and under a page, of a site they may edit. */
    private function refuseSitesOutOfReach(Page $copy): void
    {
        $actor = auth()->user();

        if ($actor === null) {
            return;
        }

        $sites = SiteAccess::forActor($actor);
        $parent = $copy->parent_id === null ? null : Page::query()->find($copy->parent_id);

        throw_unless(
            $sites->canSiteId((int) $copy->site_id) && (! $parent instanceof Page || $sites->canSiteId((int) $parent->site_id)),
            AuthorizationException::class,
        );
    }

    /** The original's address, without the number it got when it was a copy itself. */
    private function slugBase(Page $page, Translation $translation): string
    {
        $slug = trim($translation->slug ?? '', '/');

        // The home page has no words in its address.
        if ($slug === '') {
            return SlugGenerator::slug($translation->title ?? $page->name);
        }

        return preg_match('/ \((\d+)\)$/', $page->name, $matches) === 1
            ? Str::chopEnd($slug, '-' . $matches[1])
            : $slug;
    }

    private function slugExists(Page $page, Translation $translation, string $slug, string $url): bool
    {
        if (SiteAccess::current()->query(PageUrl::class)
            ->where('site_id', $page->site_id)
            ->where('language_id', $translation->language_id)
            ->where('url', $url)
            ->enabled()
            ->exists()) {
            return true;
        }

        return SiteAccess::current()->query(Translation::class)
            ->where('language_id', $translation->language_id)
            ->where('meta->slug', $slug)
            ->where('translatable_type', $page->getMorphClass())
            ->whereIn('translatable_id', SiteAccess::current()->query($page::class)
                ->select('id')
                ->where('site_id', $page->site_id)
                ->where('parent_id', $page->parent_id))
            ->exists();
    }

    private function getPageName(Page $page): string
    {
        $name = IncrementNameAction::run($page->name);

        while (SiteAccess::current()->query($page::class)->where('name', $name)->exists()) {
            $name = IncrementNameAction::run($name);
        }

        return $name;
    }
}
