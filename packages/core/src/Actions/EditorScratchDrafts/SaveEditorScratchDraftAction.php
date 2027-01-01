<?php

declare(strict_types=1);

namespace Capell\Core\Actions\EditorScratchDrafts;

use Capell\Core\Models\EditorScratchDraft;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

final class SaveEditorScratchDraftAction
{
    use AsFake;
    use AsObject;

    public const int DEFAULT_TTL_MINUTES = 60 * 24 * 7;

    /** For words somebody typed: they stay until that person uses or deletes them, or has not come back for 90 days. */
    public const int KEPT_TTL_MINUTES = 60 * 24 * 90;

    /** More than this is not kept: it would make every pause in typing slow, and no page of text comes near it. */
    public const int MAX_BYTES = 2 * 1024 * 1024;

    /** @param  array<string, mixed>  $payload */
    public static function isTooLarge(array $payload): bool
    {
        return strlen(json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) > self::MAX_BYTES;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(
        Model $record,
        Authenticatable $user,
        string $locale,
        string $context,
        array $payload,
        int $ttlMinutes = self::DEFAULT_TTL_MINUTES,
    ): EditorScratchDraft {
        $siteId = $record->getAttribute('site_id');
        $recordId = $record->getKey();

        throw_unless(is_numeric($siteId) && (int) $siteId > 0, RuntimeException::class, 'Editor scratch drafts require a site-scoped record.');
        throw_unless($recordId !== null && is_numeric($recordId), RuntimeException::class, 'Editor scratch drafts require a persisted record.');
        throw_if(trim($locale) === '' || trim($context) === '', RuntimeException::class, 'Editor scratch drafts require a locale and context.');

        return $record->getConnection()->transaction(function () use ($record, $user, $locale, $context, $payload, $ttlMinutes, $siteId, $recordId): EditorScratchDraft {
            $record->newQuery()->whereKey($recordId)->lockForUpdate()->firstOrFail();
            $savedAt = CarbonImmutable::now('UTC');

            /** @var EditorScratchDraft $draft */
            $draft = EditorScratchDraft::query()->updateOrCreate(
                [
                    'user_id' => $user->getAuthIdentifier(),
                    'site_id' => (int) $siteId,
                    'locale' => $locale,
                    'record_type' => $record->getMorphClass(),
                    'record_id' => (int) $recordId,
                    'context' => $context,
                ],
                [
                    'payload' => $payload,
                    'content_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
                    'revision' => (string) Str::uuid(),
                    'saved_at' => $savedAt,
                    'expires_at' => $savedAt->addMinutes(max(1, $ttlMinutes)),
                ],
            );

            return $draft->refresh();
        });
    }
}
