<?php

declare(strict_types=1);

use Capell\Admin\Filament\Configurators\Pages\ResultsPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Models\Blueprint;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Only text that was loaded from the page keeps its own markup. Text that is put into the open form, whether into
 * a text box, into anything above one or with a kept copy, is written the way the editor writes typed text.
 */

beforeEach(function (): void {
    $this->desk = new PageDraftDesk;
    $this->page = $this->desk->page;
    Filament::bootCurrentPanel();
    $this->open = fn (): Testable => Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()]);
    $this->row = fn (Testable $form): string => sprintf('data.translations.%s', array_key_first($form->get('data.translations')));
    $this->putIn = '<p class="intro">Hello <span data-made-up="1">there</span></p>';
});

afterEach(function (): void {
    $this->desk->close();
});

it('writes text that is put in above a text box the way the editor writes typed text', function (): void {
    $form = ($this->open)();
    $row = ($this->row)($form);

    $form->set($row, [...$form->get($row), 'content' => $this->putIn]);

    expect($form->get($row . '.content'))->toBeArray()
        ->and(json_encode($form->get($row . '.content')))->not->toContain('"stored"');

    $form->call('saveAndPublish')->assertHasNoErrors();

    expect($this->page->translations()->sole()->content)->toBe('<p>Hello there</p>');
});

it('writes text that a kept copy holds the way the editor writes typed text', function (): void {
    $form = ($this->open)();
    $copy = $form->get('data');
    data_set($copy, Str::after(($this->row)($form), 'data.') . '.content', $this->putIn);

    $form->call('restoreBrowserCopy', $copy)->assertReturned(true)->call('saveAndPublish')->assertHasNoErrors();

    expect($this->page->translations()->sole()->content)->toBe('<p>Hello there</p>');
});

it('writes text that a kept copy holds for another text box of the row the way the editor writes typed text', function (): void {
    $blueprint = Blueprint::factory()->page()->admin('configurator', ResultsPageConfigurator::getKey())->createOne();
    $this->page = $this->desk->pageNamed('Search', ['blueprint_id' => $blueprint->getKey()]);
    $form = ($this->open)();
    $box = ($this->row)($form) . '.meta.no_results';
    $copy = $form->get('data');
    data_set($copy, Str::after($box, 'data.'), $this->putIn);

    $form->call('restoreBrowserCopy', $copy)->assertReturned(true);

    // A tab that is cloned from this row fills its text boxes again, and would take plain text for stored text.
    expect($form->get($box))->toBeArray()
        ->and(json_encode($form->get($box)))->not->toContain('"stored"');
});

it('keeps the markup of stored text that comes back with a kept copy', function (): void {
    $stored = '<div class="made-up">Hello <span data-made-up="1">there</span></div>';
    $this->page->translations()->sole()->update(['content' => $stored]);
    $form = ($this->open)();

    $form->call('restoreBrowserCopy', $form->get('data'))->assertReturned(true)->call('saveAndPublish')->assertHasNoErrors();

    expect($this->page->translations()->sole()->content)->toBe($stored);
});
