<?php

declare(strict_types=1);

use Capell\Admin\Tests\Fixtures\ContentBlockPictureForm;
use Capell\Core\Models\Page;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAsAdmin();
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
});

/** @return array<int, mixed> */
function pictureBlocks(int $count): array
{
    return array_fill(0, $count, ['type' => 'content', 'data' => ['content' => '<p>Text</p>']]);
}

function reopen(Testable $form): Testable
{
    return Livewire::test(ContentBlockPictureForm::class, [
        'record' => $form->get('record')->fresh(),
        'stored' => $form->get('stored'),
    ]);
}

/** @return list<string> the item keys of the blocks, in order */
function blockKeys(Testable $form): array
{
    return array_map(strval(...), array_keys($form->get('data.content')));
}

/** @return list<string|null> the picture each block shows, by name */
function shownPictures(Testable $form): array
{
    $names = $form->get('record')->fresh()->getMedia('media')->pluck('name', 'uuid');

    return array_values(array_map(
        fn (array $block): ?string => $names[array_values($block['data']['media'] ?? [])[0] ?? ''] ?? null,
        $form->get('data.content'),
    ));
}

function choosePicture(Testable $form, int $block, string $name): Testable
{
    $path = 'data.content.' . blockKeys($form)[$block] . '.data.media';

    // As in the browser: the old picture is taken out of the box before another is dropped in.
    return $form->set($path, [])->set($path, [UploadedFile::fake()->image($name . '.jpg', 20, 20)]);
}

function sharedPicture(Page $page): void
{
    $page->addMedia(UploadedFile::fake()->image('before.jpg', 20, 20))->usingName('before')->toMediaCollection('media', 'public');
}

it('keeps a picture of its own in each block', function (): void {
    $form = Livewire::test(ContentBlockPictureForm::class, ['record' => Page::factory()->createOne(), 'stored' => pictureBlocks(2)]);

    choosePicture($form, 0, 'one');
    choosePicture($form, 1, 'two')->call('save')->assertHasNoErrors();

    expect(shownPictures(reopen($form)))->toBe(['one', 'two'])
        ->and($form->get('record')->getMedia('media')->first()?->getCustomProperty('width'))->toBe(20);
});

it('keeps the picture of a block that has just been added', function (): void {
    $form = Livewire::test(ContentBlockPictureForm::class, ['record' => Page::factory()->createOne(), 'stored' => pictureBlocks(1)]);
    choosePicture($form, 0, 'one');

    $form->callAction(TestAction::make('add')->schemaComponent('content')->arguments(['block' => 'content']));
    choosePicture($form, 1, 'two')->call('save')->assertHasNoErrors();

    expect(shownPictures(reopen($form)))->toBe(['one', 'two']);
});

it('shows a picture stored before in every block, and keeps it where it is not replaced', function (int $replaced, array $expected): void {
    $page = Page::factory()->createOne();
    sharedPicture($page);

    $form = Livewire::test(ContentBlockPictureForm::class, ['record' => $page, 'stored' => pictureBlocks(2)]);
    expect(shownPictures($form))->toBe(['before', 'before']);

    choosePicture($form, $replaced, 'new')->call('save')->assertHasNoErrors();

    expect(shownPictures(reopen($form)))->toBe($expected);
})->with([
    'the first block replaces it' => [0, ['new', 'before']],
    'the second block replaces it' => [1, ['before', 'new']],
]);

it('takes a shared picture from one block only, and deletes it with the last', function (): void {
    $page = Page::factory()->createOne();
    sharedPicture($page);
    $form = Livewire::test(ContentBlockPictureForm::class, ['record' => $page, 'stored' => pictureBlocks(2)]);

    $form->set('data.content.' . blockKeys($form)[0] . '.data.media', [])->call('save');
    $form = reopen($form);
    expect(shownPictures($form))->toBe([null, 'before']);

    $form->set('data.content.' . blockKeys($form)[1] . '.data.media', [])->call('save');

    expect(shownPictures(reopen($form)))->toBe([null, null])
        ->and($page->fresh()->getMedia('media'))->toBeEmpty();
});

it('gives a duplicated block the same picture, and its own once replaced', function (int $replaced, array $expected): void {
    $form = Livewire::test(ContentBlockPictureForm::class, ['record' => Page::factory()->createOne(), 'stored' => pictureBlocks(1)]);
    choosePicture($form, 0, 'one')->call('save');
    $form = reopen($form);

    $form->callAction(TestAction::make('clone')->schemaComponent('content')->arguments(['item' => blockKeys($form)[0]]));
    $form->call('save')->assertHasNoErrors();
    $form = reopen($form);
    expect(shownPictures($form))->toBe(['one', 'one'])
        ->and(array_unique(array_column(array_column(array_column($form->get('stored'), 'data'), '__capell'), 'instance_id')))->toHaveCount(2);

    choosePicture($form, $replaced, 'two')->call('save');

    expect(shownPictures(reopen($form)))->toBe($expected);
})->with([
    'the copy is replaced' => [1, ['one', 'two']],
    'the original is replaced' => [0, ['two', 'one']],
]);
