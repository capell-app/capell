<?php

declare(strict_types=1);

use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\MySqlKeyOrder;
use Illuminate\Support\Facades\DB;

it('keeps the blocks of an unsaved page in the order the author gave them', function (): void {
    $payload = ['translations' => ['content' => [
        'record-9' => ['type' => 'heading', 'data' => ['text' => 'First', 'link' => '/storage/12/photo.jpg']],
        'record-10' => ['type' => 'text', 'data' => ['text' => 'Second']],
        'record-1' => ['type' => 'image', 'data' => []],
    ]]];
    $draft = SaveEditorScratchDraftAction::run(Page::factory()->createOne(), User::factory()->createOne(), 'en', 'page-editor', $payload);
    MySqlKeyOrder::store(TableName::resolve('editor_scratch_drafts'), 'payload', $draft->getKey());

    expect(EditorScratchDraft::query()->sole()->payload)->toBe($payload)
        // The scan for unused files reads this column as text.
        ->and(stripslashes((string) DB::table(TableName::resolve('editor_scratch_drafts'))->value('payload')))->toContain('/storage/12/photo.jpg');
});

it('still reads a draft that was stored before', function (): void {
    $draft = SaveEditorScratchDraftAction::run(Page::factory()->createOne(), User::factory()->createOne(), 'en', 'page-editor', ['name' => 'New']);
    DB::table(TableName::resolve('editor_scratch_drafts'))->where('id', $draft->getKey())->update(['payload' => '{"name":"Old"}']);

    expect(EditorScratchDraft::query()->sole()->payload)->toBe(['name' => 'Old']);
});
