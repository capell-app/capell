<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\PageDraft;
use Illuminate\Support\Collection;

/** Every page form that is kept and not saved: the ones in the drafts of pages, and people's own beside them. */
final class KeptPageForms
{
    /** @return Collection<int, non-empty-array<array-key, mixed>> */
    public static function all(int|string|null $record = null): Collection
    {
        $shared = PageDraft::query()->when($record !== null, fn ($query) => $query->where('record_id', $record))->get()->map(static fn (PageDraft $draft): array => $draft->part('form') ?? []);
        $own = EditorScratchDraft::query()->when($record !== null, fn ($query) => $query->where('record_id', $record))->get()->map(static fn (EditorScratchDraft $draft): array => $draft->payload);

        return $shared->concat($own)->reject(static fn (array $form): bool => $form === [])->values();
    }

    /** @return array<array-key, mixed> */
    public static function sole(int|string|null $record = null): array
    {
        return self::all($record)->sole();
    }
}
