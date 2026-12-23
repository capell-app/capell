<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Livewire\Header\AdminTools;
use Capell\Admin\Support\Diagnostics\PageTreeSiteHealthReportExtender;
use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

function pageTreeHealthRow(): DiagnosticCheckData
{
    $extender = collect(app()->tagged(SiteHealthReportExtender::TAG))->first(static fn (object $extender): bool => $extender instanceof PageTreeSiteHealthReportExtender);

    return $extender->sections()[0]->checks[0];
}

it('says a page was not saved, and keeps the words, when someone else is changing the pages', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Before']);
    $busy = true;
    Page::saving(static function () use (&$busy): void {
        throw_if($busy, PageTreeBusyException::class);
    });

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'My new words'])
        ->callAction('save')
        ->assertNotified((string) __('capell::message.page_tree_busy'))
        ->assertSchemaStateSet(['name' => 'My new words']);

    expect($page->fresh()->name)->toBe('Before');

    $busy = false;
    $editor->callAction('save')->assertHasNoFormErrors();

    expect($page->fresh()->name)->toBe('My new words');
});

it('repairs a wrong page tree from the admin tools without changing any page', function (): void {
    $page = Page::factory()->createOne();
    Page::factory()->parent($page)->count(2)->create();
    DB::table('pages')->update(['_lft' => 1, '_rgt' => 2, 'updated_at' => '2026-01-02 03:04:05']);
    test()->actingAsAdmin();

    Livewire::test(AdminTools::class)->call('siteTree')->assertOk();

    expect(CheckPageTreeAction::run()->isSound())->toBeTrue()
        ->and(DB::table('pages')->where('updated_at', '2026-01-02 03:04:05')->count())->toBe(3);
});

it('shows in Site Health whether every page is under its own parent', function (): void {
    $page = Page::factory()->createOne();
    Page::factory()->parent($page)->createOne();

    expect(pageTreeHealthRow()->status)->toBe('green')
        ->and(pageTreeHealthRow()->remediation)->toBeNull();

    DB::table('pages')->update(['_lft' => 1, '_rgt' => 2]);

    expect(pageTreeHealthRow()->status)->toBe('amber')
        ->and(pageTreeHealthRow()->detail)->toContain('Every address still works')
        ->and(pageTreeHealthRow()->remediation)->toContain('php artisan capell:repair-page-tree');
});
