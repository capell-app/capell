<?php

declare(strict_types=1);

use Capell\Core\Actions\Diagnostics\BuildDoctorReportAction;
use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Actions\PageTree\RepairPageTreeAction;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Diagnostics\DoctorCheckOutcome;
use Capell\Core\Models\Page;
use Capell\Core\Support\Upgrade\RepairPageTreeUpgradeStep;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** @return array{first: Page, second: Page, third: Page, trashed: Page, other: Page} */
function pagesWithTheSamePlace(): array
{
    $first = Page::factory()->withTranslations()->createOne(['name' => 'First']);
    $third = Page::factory()->parent($first)->withTranslations()->createOne(['name' => 'Third']);
    $second = Page::factory()->parent($first)->withTranslations()->createOne(['name' => 'Second']);
    $trashed = Page::factory()->parent($second)->createOne(['name' => 'In the trash']);
    $other = Page::factory()->withTranslations()->createOne(['name' => 'Other site']);
    $trashed->delete();

    // Second is listed before Third although it was created after it, and the other site's page shares First's place.
    foreach ([[$first, 1, 2, 0], [$second, 3, 4, 0], [$trashed, 3, 4, 2], [$third, 5, 6, 1], [$other, 1, 8, 0]] as [$page, $left, $right, $depth]) {
        DB::table('pages')->where('id', $page->id)->update(['_lft' => $left, '_rgt' => $right, 'depth' => $depth, 'updated_at' => '2026-01-02 03:04:05']);
    }

    return ['first' => $first, 'second' => $second, 'third' => $third, 'trashed' => $trashed, 'other' => $other];
}

/** @return array<string, mixed> everything stored about pages and addresses except the tree numbers */
function pagesWithoutTheirPlaces(): array
{
    return [
        'pages' => DB::table('pages')->orderBy('id')->get()->map(static fn (stdClass $page): array => array_diff_key((array) $page, ['_lft' => 0, '_rgt' => 0, 'depth' => 0]))->all(),
        'addresses' => DB::table('page_urls')->orderBy('id')->get()->map(static fn (stdClass $url): array => (array) $url)->all(),
    ];
}

function pageTreeDoctorCheck(): array
{
    $check = BuildDoctorReportAction::run(includePackageDoctors: false)->checks->firstWhere('id', 'core.pages.tree');

    return [$check?->outcome(), $check?->message, $check?->remediation];
}

it('rebuilds the tree from the parents and changes nothing else', function (): void {
    ['first' => $first, 'second' => $second, 'third' => $third, 'trashed' => $trashed, 'other' => $other] = pagesWithTheSamePlace();
    $before = pagesWithoutTheirPlaces();
    $events = 0;
    Page::saved(static function () use (&$events): void {
        $events++;
    });

    expect(CheckPageTreeAction::run()->isSound())->toBeFalse()
        ->and(CheckPageTreeAction::run()->hasSoundParents())->toBeTrue();

    $repair = RepairPageTreeAction::run();

    expect($repair->moved)->toBeGreaterThan(0)
        ->and($repair->brokenParentIds)->toBe([])
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue()
        ->and(DB::table('pages')->orderBy('_lft')->pluck('id')->all())->toBe([$first->id, $second->id, $trashed->id, $third->id, $other->id])
        ->and(DB::table('pages')->orderBy('_lft')->pluck('depth')->all())->toBe([0, 1, 2, 1, 0])
        ->and(pagesWithoutTheirPlaces())->toEqual($before)
        ->and($events)->toBe(0)
        ->and(RepairPageTreeAction::run()->moved)->toBe(0);
});

it('repairs the tree through the model without saving any page', function (): void {
    pagesWithTheSamePlace();
    $before = pagesWithoutTheirPlaces();

    expect(Page::fixTree())->toBeGreaterThan(0)
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue()
        ->and(pagesWithoutTheirPlaces())->toEqual($before);
});

it('puts a page without a usable parent at the top level and says which page it is', function (): void {
    ['third' => $third, 'other' => $other] = pagesWithTheSamePlace();
    DB::table('pages')->where('id', $third->id)->update(['parent_id' => $other->id]);

    expect(Artisan::call('capell:repair-page-tree', ['--check' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('#' . $third->id)->toContain('php artisan capell:repair-page-tree')
        ->and(CheckPageTreeAction::run()->isSound())->toBeFalse()
        ->and(Artisan::call('capell:repair-page-tree'))->toBe(0)
        ->and(Artisan::output())->toContain('The page tree is right again')->toContain('choose its parent')
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue()
        ->and(CheckPageTreeAction::run()->brokenParentIds)->toBe([$third->id])
        ->and(DB::table('pages')->where('id', $third->id)->value('parent_id'))->toBe($other->id)
        ->and(DB::table('pages')->where('id', $third->id)->value('depth'))->toBe(0);
});

it('says so when there is nothing to repair', function (): void {
    Page::factory()->createOne();

    expect(Artisan::call('capell:repair-page-tree', ['--check' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Every page is under the parent it belongs to.')
        ->and(Artisan::call('capell:repair-page-tree'))->toBe(0)
        ->and(Artisan::output())->toContain('nothing was changed');
});

it('warns in the doctor until the tree is repaired', function (): void {
    pagesWithTheSamePlace();
    [$outcome, $message, $remediation] = pageTreeDoctorCheck();

    expect($outcome)->toBe(DoctorCheckOutcome::Warning)
        ->and($message)->toContain('Every address still works')
        ->and($remediation)->toContain('php artisan capell:repair-page-tree');

    RepairPageTreeAction::run();

    expect(pageTreeDoctorCheck()[0])->toBe(DoctorCheckOutcome::Passed);
});

it('repairs the tree during the upgrade only when every page has a usable parent', function (bool $usable): void {
    ['third' => $third, 'other' => $other] = pagesWithTheSamePlace();

    if (! $usable) {
        DB::table('pages')->where('id', $third->id)->update(['parent_id' => $other->id]);
    }

    $context = new UpgradeContext([], [], []);
    $step = collect(app()->tagged('capell.upgrade-steps'))->first(static fn (object $step): bool => $step instanceof RepairPageTreeUpgradeStep);

    expect($step)->toBeInstanceOf(RepairPageTreeUpgradeStep::class)
        ->and($step->shouldRun($context))->toBeTrue()
        ->and($step->run($context))->toBeTrue()
        ->and(CheckPageTreeAction::run()->isSound())->toBe($usable)
        ->and(implode(' ', $context->takeNotes()))->toContain($usable ? 'The page tree is right again' : 'php artisan capell:repair-page-tree');

    RepairPageTreeAction::run();

    expect($step->shouldRun($context))->toBeFalse()
        ->and($step->rollback($context))->toBeTrue();
})->with(['every parent usable' => true, 'one parent on another site' => false]);
