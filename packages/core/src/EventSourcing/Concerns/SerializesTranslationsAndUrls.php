<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Concerns;

use Capell\Core\Actions\SoftDeletePageUrlsAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Contracts\Translatable;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The part of a version every page-like record shares: its translations and its
 * web addresses. A serializer for a package's own record uses this beside its
 * own columns, so a restored version brings back words and addresses the same
 * way for each of them.
 */
trait SerializesTranslationsAndUrls
{
    /**
     * @param  Model&Pageable<*>&Translatable  $page
     * @return array{translations: list<array<string, mixed>>, pageUrls: list<array<string, mixed>>}
     */
    private function captureTranslationsAndUrls(Model&Pageable&Translatable $page): array
    {
        // Force a fresh load (not loadMissing): capture runs after a write, so
        // the database is the source of truth — a stale or empty in-memory
        // relation must never be snapshotted.
        $page->load(['translations', 'pageUrls']);

        return [
            'translations' => array_values($page->translations
                ->map(static fn (Translation $translation): array => [
                    'language_id' => $translation->language_id,
                    'title' => $translation->title,
                    'content' => $translation->getRawOriginal('content'),
                    'meta' => $translation->meta,
                ])
                ->all()),
            'pageUrls' => array_values($page->pageUrls
                ->map(static fn (PageUrl $pageUrl): array => [
                    'language_id' => $pageUrl->language_id,
                    'site_id' => $pageUrl->site_id,
                    'url' => $pageUrl->url,
                    'target_url' => $pageUrl->target_url,
                    'status_code' => $pageUrl->getRawOriginal('status_code'),
                    'type' => $pageUrl->getRawOriginal('type'),
                    'is_manual' => (bool) $pageUrl->is_manual,
                    'status' => (bool) $pageUrl->status,
                    'notes' => $pageUrl->notes,
                    // Analytics columns: captured so a url recreated from
                    // scratch on rollback can restore its historical counts
                    // rather than resetting to zero. Existing rows keep their
                    // live counts untouched on restore (see restorePageUrls).
                    'hit_count' => (int) $pageUrl->hit_count,
                    'last_hit_at' => $pageUrl->last_hit_at?->toIso8601String(),
                ])
                ->all()),
        ];
    }

    /**
     * A version without words does not say the page had none, so the page keeps the words it has.
     *
     * @param  Model&Pageable<*>&Translatable  $page
     * @param  list<array<string, mixed>>  $translations
     */
    private function restoreTranslations(Model&Pageable&Translatable $page, array $translations): void
    {
        if ($translations === []) {
            return;
        }

        /** @var Collection<int, Translation> $existing */
        $existing = $page->translations()->withTrashed()->get()->keyBy('language_id');
        $targetLanguageIds = [];

        foreach ($translations as $data) {
            $languageId = $data['language_id'] ?? null;
            $targetLanguageIds[] = $languageId;

            $translation = $existing->get($languageId) ?? $page->translations()->make([
                'language_id' => $languageId,
            ]);

            if ($translation->trashed()) {
                $translation->restore();
            }

            $translation->forceFill([
                ...$this->stagedRowAttributes($page, $translation),
                'language_id' => $languageId,
                'title' => $data['title'] ?? null,
                'content' => $data['content'] ?? null,
                'meta' => $data['meta'] ?? null,
            ])->saveQuietly();
        }

        $page->translations()
            ->whereNotIn('language_id', $this->withoutNull($targetLanguageIds))
            ->get()
            ->each(static fn (Translation $translation): mixed => $translation->delete());
    }

    /**
     * A version without addresses does not say the page had none, so the page keeps those it has.
     *
     * @param  Model&Pageable<*>&Translatable  $page
     * @param  list<array<string, mixed>>  $pageUrls
     */
    private function restorePageUrls(Model&Pageable&Translatable $page, array $pageUrls): void
    {
        if ($pageUrls === []) {
            return;
        }

        /** @var Collection<string, PageUrl> $existing */
        $existing = $page->pageUrls()
            ->withTrashed()
            ->get()
            // The last one is used: an address of now rather than the same one deleted before.
            ->sortByDesc(static fn (PageUrl $pageUrl): bool => $pageUrl->trashed())
            ->keyBy(fn (PageUrl $pageUrl): string => $this->pageUrlIdentity([
                'site_id' => $pageUrl->site_id,
                'language_id' => $pageUrl->language_id,
                'url' => $pageUrl->url,
                'type' => $pageUrl->getRawOriginal('type'),
            ]));
        $restored = [];

        foreach ($pageUrls as $data) {
            $url = $data['url'] ?? null;
            $identity = $this->pageUrlIdentity([
                'site_id' => $data['site_id'] ?? $page->site_id,
                'language_id' => $data['language_id'] ?? null,
                'url' => $url,
                'type' => $data['type'] ?? null,
            ]);

            $existingUrl = $existing->get($identity);
            $pageUrl = $existingUrl ?? $page->pageUrls()->make();

            if ($pageUrl->trashed()) {
                $pageUrl->restore();
            }

            $pageUrl->forceFill([
                ...$this->stagedRowAttributes($page, $pageUrl),
                'language_id' => $data['language_id'] ?? null,
                'site_id' => $data['site_id'] ?? $page->site_id,
                'url' => $url,
                'target_url' => $data['target_url'] ?? null,
                'status_code' => $data['status_code'] ?? null,
                'type' => $data['type'] ?? null,
                'is_manual' => (bool) ($data['is_manual'] ?? false),
                'status' => (bool) ($data['status'] ?? true),
                'notes' => $data['notes'] ?? null,
            ]);

            // Never overwrite an existing (or revived) row's accumulated
            // analytics — a rollback restores content, not visit history. Only
            // a url recreated from scratch seeds its captured historical counts.
            if ($existingUrl === null) {
                $pageUrl->forceFill([
                    'hit_count' => (int) ($data['hit_count'] ?? 0),
                    'last_hit_at' => $data['last_hit_at'] ?? null,
                ]);
            }

            $pageUrl->saveQuietly();
            $restored[] = (int) $pageUrl->getKey();
        }

        SoftDeletePageUrlsAction::run($page, $restored);
    }

    /**
     * Model events are off during a restore, so nothing else marks a new row as part of the staged copy it is made for.
     *
     * @return array{workspace_id?: int}
     */
    private function stagedRowAttributes(Model $page, Model $row): array
    {
        return ! $row->exists && PageReviewGuard::isStagedCopy($page)
            ? ['workspace_id' => (int) $page->getAttributes()['workspace_id']]
            : [];
    }

    /**
     * The type belongs to it: a page that moved away and back has a redirect at the path of its own address.
     *
     * @param  array{site_id: mixed, language_id: mixed, url: mixed, type: mixed}  $attributes
     */
    private function pageUrlIdentity(array $attributes): string
    {
        return json_encode([
            $attributes['site_id'],
            $attributes['language_id'],
            $attributes['url'],
            $attributes['type'],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Drop only null entries from a key list — not every falsy value. A
     * language_id of 0 or an empty-string url is a real key that must still
     * participate in the whereNotIn reconciliation.
     *
     * @param  list<mixed>  $values
     * @return list<mixed>
     */
    private function withoutNull(array $values): array
    {
        return array_values(array_filter(
            $values,
            static fn (mixed $value): bool => $value !== null,
        ));
    }
}
