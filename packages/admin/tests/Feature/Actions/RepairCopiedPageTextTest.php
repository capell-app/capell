<?php

declare(strict_types=1);

use Capell\Admin\Actions\RepairCopiedPageTextAction;
use Capell\Admin\Support\Diagnostics\CopiedPageTextSiteHealthReportExtender;
use Capell\Admin\Support\Upgrade\RepairCopiedPageTextStep;
use Capell\Core\Actions\Upgrade\RunUpgradeStepAction;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;

uses(CreatesAdminUser::class)->group('page');

/** Stores the text as it is, without what saving a translation would do to it. */
function copiedTranslation(string $content, ?Page $page = null): int
{
    $page ??= Page::factory()->createOne();
    $translation = $page->translations()->create(['language_id' => $page->site->language_id, 'title' => 'Copy', 'content' => 'x', 'meta' => ['slug' => 'copy-' . $page->id]]);
    DB::table($translation->getTable())->where('id', $translation->id)->update(['content' => $content]);

    return $translation->id;
}

function contentOf(int $id): ?string
{
    $content = DB::table((new Translation)->getTable())->where('id', $id)->value('content');

    return is_string($content) ? $content : null;
}

/** @return array<string, mixed> */
function editorDocument(string $text): array
{
    return ['type' => 'doc', 'content' => [
        ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => $text]]],
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Every '],
            ['type' => 'text', 'text' => 'day', 'marks' => [['type' => 'bold']]],
        ]],
        ['type' => 'paragraph', 'content' => [['type' => 'image', 'attrs' => ['src' => '/storage/fish.jpg', 'id' => 'gone.jpg', 'alt' => 'Fish']]]],
    ]];
}

function runCopiedPageTextStep(): UpgradeContext
{
    $context = new UpgradeContext([], [], []);
    RunUpgradeStepAction::run(new RepairCopiedPageTextStep, $context);

    return $context;
}

it('puts the text of a stored document back and keeps the old value', function (): void {
    $page = Page::factory()->createOne();
    $old = json_encode(editorDocument('Fresh fish'), JSON_THROW_ON_ERROR);
    $id = copiedTranslation($old, $page);
    $page->delete();
    $dates = fn (): array => (array) DB::table($page->getTable())->where('id', $page->id)->first(['visible_from', 'visible_until', 'updated_at', 'deleted_at']);
    $before = $dates();

    $context = runCopiedPageTextStep();
    $html = contentOf($id);

    expect($html)->toContain('<h2>Fresh fish</h2>')->toContain('<strong>day</strong>')->toContain('src="/storage/fish.jpg"')
        ->and($dates())->toBe($before)
        ->and(UpgradeLogEntry::query()->where('key', RepairCopiedPageTextAction::LOG_KEY)->where('type', 'content_repair')->sole()->meta)
        ->toEqual(['translation_id' => $id, 'page_id' => $page->id, 'content' => $old])
        ->and($context->takeNotes())->toBe([trans_choice('capell-admin::message.upgrade_copied_page_text_repaired', 1, ['count' => 1])]);

    expect(RepairCopiedPageTextAction::run()['repaired'])->toBe(0)
        ->and(contentOf($id))->toBe($html)
        ->and(UpgradeLogEntry::query()->where('key', RepairCopiedPageTextAction::LOG_KEY)->where('type', 'content_repair')->count())->toBe(1);
});

it('puts the text back inside blocks and stores them as a list', function (): void {
    $id = copiedTranslation(json_encode([
        '0191f3a2-1111-7000-8000-000000000001' => ['type' => 'content', 'data' => ['content' => editorDocument('Block heading')]],
        '0191f3a2-1111-7000-8000-000000000002' => ['type' => 'divider', 'data' => []],
    ], JSON_THROW_ON_ERROR));

    RepairCopiedPageTextAction::run();
    $blocks = json_decode((string) contentOf($id), true, flags: JSON_THROW_ON_ERROR);

    expect(array_is_list($blocks))->toBeTrue()
        ->and($blocks)->toHaveCount(2)
        ->and($blocks[0]['data']['content'])->toContain('<h2>Block heading</h2>');
});

it('leaves every other text as it is', function (string $content): void {
    $id = copiedTranslation($content);

    expect(RepairCopiedPageTextAction::run()['repaired'])->toBe(0)
        ->and(contentOf($id))->toBe($content);
})->with([
    'typed text' => ['<p>{"type":"doc","content":[]}</p>'],
    'code a person shows' => ['{"type":"doc","content":"one"}'],
    'other settings' => ['{"type":"doc","content":[],"version":1}'],
    'broken code' => ['{"type":"doc","content":['],
    'blocks holding HTML' => ['[{"type":"content","data":{"content":"<p>\"doc\"</p>"}}]'],
    'a saved list whose package block keeps a document' => ['[{"type":"notes","data":{"content":{"type":"doc","content":[]}}}]'],
]);

it('goes on past a text it cannot hold, and lists it with the lost ones', function (): void {
    $this->actingAsAdmin();
    $unknown = '{"type":"doc","content":[{"type":"widgetOfAPackage","content":[{"type":"text","text":"Precious"}]}]}';
    $broken = copiedTranslation($unknown);
    $good = copiedTranslation(json_encode(editorDocument('After the bad one'), JSON_THROW_ON_ERROR));
    $lost = copiedTranslation('doc');

    $context = runCopiedPageTextStep();

    expect(contentOf($broken))->toBe($unknown)
        ->and(contentOf($good))->toContain('After the bad one')
        ->and(contentOf($lost))->toBe('doc')
        ->and($context->takeNotes())->toContain(trans_choice('capell-admin::message.upgrade_copied_page_text_left', 2, ['count' => 2]));

    $checks = fn (): array => (new CopiedPageTextSiteHealthReportExtender)->sections()[0]->checks ?? [];

    expect($checks())->toHaveCount(2);

    DB::table((new Translation)->getTable())->whereIn('id', [$lost, $broken])->update(['content' => '<p>Back</p>']);

    expect($checks())->toBe([]);
});

it('puts back the hero text and the text of an empty list of results', function (string $key): void {
    $id = copiedTranslation('<p>Text</p>');
    DB::table((new Translation)->getTable())->where('id', $id)->update(['meta' => json_encode(['slug' => 'copy', $key => editorDocument('Shown above')], JSON_THROW_ON_ERROR)]);

    expect(RepairCopiedPageTextAction::run()['repaired'])->toBe(1)
        ->and(data_get(Translation::query()->findOrFail($id)->meta, $key))->toContain('<h2>Shown above</h2>')
        ->and(data_get(Translation::query()->findOrFail($id)->meta, 'slug'))->toBe('copy')
        ->and(contentOf($id))->toBe('<p>Text</p>')
        ->and(RepairCopiedPageTextAction::run()['repaired'])->toBe(0);
})->with(['hero', 'no_results']);

it('puts back the text of cards inside a block', function (): void {
    $id = copiedTranslation(json_encode([
        '0191f3a2-1111-4000-8000-000000000001' => ['type' => 'content', 'data' => ['content' => editorDocument('Block heading')]],
        '0191f3a2-1111-4000-8000-000000000002' => ['type' => 'cards', 'data' => ['items' => [
            '0191f3a2-1111-4000-8000-000000000003' => ['title' => 'One', 'content' => editorDocument('Card heading')],
        ]]],
    ], JSON_THROW_ON_ERROR));

    RepairCopiedPageTextAction::run();
    $items = json_decode((string) contentOf($id), true, flags: JSON_THROW_ON_ERROR)[1]['data']['items'];

    expect(array_is_list($items))->toBeTrue()
        ->and($items[0]['title'])->toBe('One')
        ->and($items[0]['content'])->toContain('<h2>Card heading</h2>');
});

it('lists a text that was lost before 1.0.100, a block it cannot hold and a restored document', function (): void {
    $this->actingAsAdmin();
    $lost = copiedTranslation('<p>doc</p>');
    $broken = copiedTranslation('{"0191f3a2-1111-4000-8000-000000000001":{"type":"content","data":{"content":{"type":"doc","content":[{"type":"widgetOfAPackage"}]}}}}');

    expect(RepairCopiedPageTextAction::run())->toBe(['repaired' => 0, 'lost' => [$lost], 'failed' => [$broken]])
        ->and((new CopiedPageTextSiteHealthReportExtender)->sections()[0]->checks)->toHaveCount(2);

    DB::table((new Translation)->getTable())->where('id', $lost)->update(['content' => json_encode(editorDocument('Restored'), JSON_THROW_ON_ERROR)]);

    expect((new CopiedPageTextSiteHealthReportExtender)->sections()[0]->checks)->toHaveCount(2);
});

it('keeps Site health open when the language of a listed text was deleted', function (): void {
    $this->actingAsAdmin();
    $id = copiedTranslation('doc');
    RepairCopiedPageTextAction::run();
    Translation::query()->findOrFail($id)->language->delete();

    expect((new CopiedPageTextSiteHealthReportExtender)->sections())->toBe([]);
});

it('lists a lost text that was stored as escaped text', function (): void {
    $id = copiedTranslation('&lt;p&gt;doc&lt;/p&gt;');

    expect(RepairCopiedPageTextAction::run()['lost'])->toBe([$id]);
});

it('lists a repaired page again when an older version brings the code back', function (string $where): void {
    $this->actingAsAdmin();
    $id = copiedTranslation(json_encode(editorDocument('Fresh fish'), JSON_THROW_ON_ERROR));
    RepairCopiedPageTextAction::run();

    expect((new CopiedPageTextSiteHealthReportExtender)->sections())->toBe([]);

    $old = $where === 'content'
        ? ['content' => json_encode(editorDocument('Fresh fish'), JSON_THROW_ON_ERROR)]
        : ['meta' => json_encode(['slug' => 'copy', 'hero' => editorDocument('Shown above')], JSON_THROW_ON_ERROR)];
    DB::table((new Translation)->getTable())->where('id', $id)->update($old);

    expect((new CopiedPageTextSiteHealthReportExtender)->sections()[0]->checks)->toHaveCount(1);
})->with(['content', 'meta']);
