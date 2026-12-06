<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\EditRecordHeadingExtender;
use Capell\Admin\Tests\Fixtures\RecordHeading\CapellHeadingEditLayout;
use Capell\Admin\Tests\Fixtures\RecordHeading\MarkerAfterHeadingExtender;
use Capell\Admin\Tests\Fixtures\RecordHeading\PlainEditLayout;
use Capell\Core\Models\Layout;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    test()->actingAsAdmin();

    // The heading hook is registered on the admin panel, as it is when the panel serves a request.
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
    app()->tag([MarkerAfterHeadingExtender::class], EditRecordHeadingExtender::TAG);
});

it('shows heading extensions under the title of an edit page that has no Capell heading code', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Checkout layout']);

    Livewire::test(PlainEditLayout::class, ['record' => $layout->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeHtmlInOrder([
            'fi-header-heading',
            'Checkout layout',
            '<span data-heading-marker="after">' . $layout->getKey() . '</span>',
        ]);
});

it('keeps heading extensions in the title of a page that builds its heading through Capell, without repeating them', function (): void {
    $layout = Layout::factory()->createOne();

    $html = Livewire::test(CapellHeadingEditLayout::class, ['record' => $layout->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeHtml('<span data-heading-marker="title">' . $layout->getKey() . '</span>')
        ->html();

    expect($html)->not->toContain('data-heading-marker="after"');
});

it('leaves edit pages without Capell heading code alone when the panel option is off', function (): void {
    config(['capell-admin.edit_record_heading.every_edit_page' => false]);
    $layout = Layout::factory()->createOne();

    $html = Livewire::test(PlainEditLayout::class, ['record' => $layout->getRouteKey()])
        ->assertSuccessful()
        ->html();

    expect($html)->not->toContain('data-heading-marker');
});
