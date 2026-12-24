<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Holds a page's staged copy as Publishing Studio does: under the page's uuid, and hidden outside its workspace. */
final class StagedCopies
{
    public const int WORKSPACE = 42;

    public static int $workspace = 0;

    /** @param  bool  $noticesRefusal  a release from before the editor could refuse goes on as if the copy was saved */
    public function __construct(private readonly bool $noticesRefusal = true) {}

    public static function of(Page $page): Page
    {
        $copy = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', self::WORKSPACE)->first();

        if ($copy instanceof Page) {
            return $copy;
        }

        $copy = $page->refresh()->replicate()->forceFill(['uuid' => $page->uuid, 'workspace_id' => self::WORKSPACE]);
        // The words are in rows of their own, and the clock can go on between the two. Here it always does.
        $copy->setUpdatedAt(now()->subSecond())->saveQuietly();

        foreach ($page->translations()->get() as $translation) {
            $translation->replicate()->forceFill(['translatable_id' => $copy->getKey(), 'workspace_id' => self::WORKSPACE])->saveQuietly();
        }

        return $copy;
    }

    public function stageForReview(EditPage $editor): bool
    {
        $page = $editor->record;
        $editor->record = self::of($page);
        // The form's own words become the copy's.
        Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $editor->record)->forceDelete();

        try {
            $saved = $this->runInRecordContext($editor->record, fn (): bool => $editor->saveFormOnly());
        } finally {
            $editor->record = $page;
        }

        if ($this->noticesRefusal) {
            return $saved;
        }

        Notification::make('staged')->success()->title('Saved in the workspace')->send();
        $editor->redirect('/admin/the-copy');

        return true;
    }

    public function saveAsDraft(EditPage $editor): void
    {
        $editor->saveAsDraftWithLocation(['location' => 'new']);
    }

    public function saveAsDraftWithLocation(EditPage $editor): void
    {
        DB::transaction(fn (): true => $this->stageForReview($editor) ?: throw new Halt);
    }

    public function runInRecordContext(Model $record, callable $callback): mixed
    {
        return $this->in((int) $record->getAttribute('workspace_id'), $callback);
    }

    public function runForRecordKey(string $modelClass, int|string $key, callable $callback): mixed
    {
        return $this->in((int) $modelClass::query()->withoutGlobalScopes()->whereKey($key)->value('workspace_id'), $callback);
    }

    private function in(int $workspace, callable $callback): mixed
    {
        $before = self::$workspace;
        self::$workspace = $workspace;

        try {
            return $callback();
        } finally {
            self::$workspace = $before;
        }
    }
}
