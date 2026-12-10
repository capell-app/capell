<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class);

it("draws each lazy dashboard panel's loading box at about its loaded height", function (bool $workFirst, string $height): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    // Recent changes is left out of the work-first dashboard until there is a change to list.
    Page::factory()->createOne(['site_id' => $site->id]);
    config()->set('capell-admin.dashboard.work_first.enabled', $workFirst);

    $html = (string) get(CapellDashboard::getUrl())->assertOk()->getContent();

    // Filament draws every loading box at 8rem, so the status tiles and tables grew and pushed the page down on load.
    expect($html)->toContain('fi-loading-section')
        ->and($html)->toContain('height: 10rem')
        ->and($html)->toContain('height: ' . $height);
})->with([
    'work-first, with the recent changes table' => [true, '20rem'],
    'classic' => [false, '10rem'],
]);
