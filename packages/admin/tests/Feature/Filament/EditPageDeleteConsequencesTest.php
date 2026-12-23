<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('pages');

it('names the child pages and URLs a page delete affects in the edit page confirm modal', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne();
    Page::factory()->count(2)->sequence(['name' => 'Weddings'], ['name' => 'Parties & balls'])
        ->create(['parent_id' => $page->getKey(), 'site_id' => $page->site_id]);

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction('delete')
        ->assertActionMounted('delete');

    $modal = $component->instance()->getMountedAction()?->getModalContent();

    expect((string) $modal?->render())->not->toContain('2 child pages')
        ->toContain('This also deletes the 2 pages under it: Weddings, Parties &amp; balls.');
});
