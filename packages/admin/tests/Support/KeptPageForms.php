<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Illuminate\Support\Collection;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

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

    /**
     * Somebody comes back to a page they left without saving, and presses Restore.
     *
     * @param  class-string<Component>  $editor
     */
    public static function reopen(string $editor, Page $page): Testable
    {
        $kept = EditorScratchDraft::query()->where('record_id', $page->getKey())->where('user_id', auth()->id())->latest('id')->firstOrFail();

        return Livewire::test($editor, ['record' => $page->getRouteKey()])
            ->call('restoreEditorScratchDraft', $page->getKey(), $kept->payload, $kept->getKey(), $kept->revision, $kept->content_hash);
    }
}
