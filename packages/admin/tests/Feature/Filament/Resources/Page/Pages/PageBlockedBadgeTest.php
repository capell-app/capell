<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    test()->actingAsAdmin();
});

/**
 * A site that requires English and Welsh, with one page that has both (ready) and one that has
 * only English, so the publishing readiness report finds Critical Welsh blockers on it.
 *
 * @return array{0: Page, 1: Page, 2: Language}
 */
function blockedBadgePages(): array
{
    $english = Language::factory()->english()->createOne();
    $welsh = Language::factory()->forCountry('Welsh', 'cy', 'cy', 'gb-wls', order: 2)->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $welsh])->createOne([
        'admin' => ['require_translations' => [$english->code, $welsh->code]],
    ]);
    $blueprint = Blueprint::factory()->page()->createOne([
        'admin' => ['require_translations' => [$english->code, $welsh->code]],
    ]);

    $ready = Page::factory()->site($site)->type($blueprint)->withTranslations([$english, $welsh])->createOne(['name' => 'Ready page']);
    $blocked = Page::factory()->site($site)->type($blueprint)->withTranslations($english)->createOne(['name' => 'Blocked page']);

    foreach ([[$ready, $english, '/ready'], [$ready, $welsh, '/cy/ready'], [$blocked, $english, '/blocked']] as [$page, $language, $url]) {
        PageUrl::factory()->page($page)->site($site)->state(['language_id' => $language->id, 'status' => true, 'url' => $url])->createOne();
    }

    return [$ready, $blocked, $welsh];
}

function blockedBadgeStatus(Page $page): string
{
    return resolve(PageTableStatusResolver::class)->resolve($page)->shortLabel;
}

it('marks a page with a Critical publishing-readiness finding as Blocked on the Pages list', function (): void {
    [$ready, $blocked] = blockedBadgePages();
    $label = __('capell-admin::table.publish_status_blocked');

    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$ready, $blocked])
        ->assertTableColumnStateSet('publish_status', [$label, blockedBadgeStatus($blocked)], $blocked)
        ->assertTableColumnStateSet('publish_status', [blockedBadgeStatus($ready)], $ready);
});

it('shows the Blocked badge in the page editor naming each blocker, and none on a ready page', function (): void {
    [$ready, $blocked, $welsh] = blockedBadgePages();

    $panel = Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $blocked->getKey()])
        ->assertSeeHtml('data-publish-blocked')
        ->assertSee(__('capell-admin::publish_panel.blocked'))
        ->assertSeeHtml('data-publish-blockers')
        ->assertSee(__('capell-admin::reports.publishing_readiness_missing_url_title', ['language' => $welsh->name]))
        ->assertDontSee(__('capell-admin::publish_panel.readiness_ready'));

    expect($panel->instance()->blockers())->toContain(
        __('capell-admin::reports.publishing_readiness_missing_translation_title', ['language' => $welsh->name]),
        __('capell-admin::reports.publishing_readiness_missing_url_title', ['language' => $welsh->name]),
    );

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $ready->getKey()])
        ->assertDontSeeHtml('data-publish-blocked')
        ->assertSee(__('capell-admin::publish_panel.readiness_ready'));
});

it('reads the Blocked badges for a whole list page in the same number of queries for 10 rows as for 25', function (): void {
    [, $blocked] = blockedBadgePages();

    $queriesForListOf = function (int $rows) use ($blocked): int {
        $missing = $rows - Page::query()->count();

        for ($i = 0; $i < $missing; $i++) {
            $page = $blocked->replicate(['uuid']);
            $page->name = 'Blocked page ' . $i;
            $page->save();
        }

        $component = Livewire::test(ListPages::class)->set('tableRecordsPerPage', 50);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $component->call('$refresh')->assertTableColumnStateSet('publish_status', [__('capell-admin::table.publish_status_blocked'), blockedBadgeStatus($blocked)], $blocked);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $ten = $queriesForListOf(10);

    expect($queriesForListOf(25))->toBe($ten);
});
