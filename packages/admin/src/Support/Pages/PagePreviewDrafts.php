<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\Actions\EditorScratchDrafts\DiscardEditorScratchDraftAction;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * What a save would write, kept for one person while they preview a page. It is theirs alone, lasts as long as
 * the preview link, and goes when they save, publish or discard. Nothing that visitors see ever reads it.
 */
final class PagePreviewDrafts
{
    public const int MINUTES = 30;

    private const string CONTEXT = 'page-preview';

    /** The preview may run in another language than the admin, so the draft is not kept by the admin's. */
    private const string LOCALE = '*';

    /**
     * @param  array<array-key, mixed>  $attributes  The page's own fields
     * @param  array<int, array<array-key, mixed>>  $translations  Each language's fields, by language id
     */
    public static function keep(Model $page, Authenticatable $user, array $attributes, array $translations): void
    {
        SaveEditorScratchDraftAction::run(
            record: $page,
            user: $user,
            locale: self::LOCALE,
            context: self::CONTEXT,
            payload: ['page' => $attributes, 'translations' => $translations],
            ttlMinutes: self::MINUTES,
        );
    }

    /** @return array{page: array<array-key, mixed>, translations: array<array-key, mixed>}|null */
    public static function of(Model $page, Authenticatable $user): ?array
    {
        $payload = SiteAccess::forActor($user, acrossAssignedSites: true)->query(EditorScratchDraft::class)
            ->forEditor($user, $page, self::LOCALE, self::CONTEXT)
            ->where('expires_at', '>', now())
            ->first()
            ?->payload;

        return is_array($payload) && is_array($payload['page'] ?? null) && is_array($payload['translations'] ?? null)
            ? ['page' => $payload['page'], 'translations' => $payload['translations']]
            : null;
    }

    public static function forget(Model $page, Authenticatable $user): void
    {
        DiscardEditorScratchDraftAction::run($page, $user, self::LOCALE, self::CONTEXT);
    }
}
