<?php

declare(strict_types=1);

use Acme\HostPanel\HostNavigationGroup;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\AdminNavigationOrganiser;
use Capell\Core\Support\Permissions\DeveloperTools;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);
});

/** @param list<NavigationGroup> $groups
 * @return array<string, array<int, string>>
 */
function organisedLabels(array $groups): array
{
    $labels = [];
    foreach ($groups as $group) {
        $labels[PlainLabel::from($group->getLabel()) ?? ''] = collect($group->getItems())->map(fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()))->values()->all();
    }

    return $labels;
}

it('puts the dashboard first and every other item in its fixed group, in group order', function (): void {
    $groups = resolve(AdminNavigationOrganiser::class)->organise([
        NavigationGroup::make()->items([
            NavigationItem::make('Settings tool')->group(NavigationGroupEnum::Settings)->url('/admin/tool'),
            NavigationItem::make('Bookings')->group('Bookings')->url('/admin/bookings'),
            NavigationItem::make('Forms')->group(NavigationGroupEnum::Marketing)->url('/admin/forms'),
            NavigationItem::make('Dashboard')->key(CapellDashboard::class)->url('/admin'),
            NavigationItem::make('Menus')->group(NavigationGroupEnum::Website)->url('/admin/menus'),
            NavigationItem::make('Pages')->key(PageResource::class)->group(NavigationGroupEnum::Website)->url('/admin/pages'),
        ]),
    ]);

    expect(organisedLabels($groups))->toBe([
        '' => ['Dashboard'],
        'Website' => ['Pages', 'Menus'],
        'Grow' => ['Forms'],
        'Settings' => ['Settings tool'],
        'Bookings' => ['Bookings'],
    ])->and($groups[1]->isCollapsed())->toBeFalse()
        ->and($groups[2]->isCollapsed())->toBeTrue();
});

it("shows the site's own groups by their names, after Capell's and closed, in the order the site gave them", function (): void {
    test()->actingAsAdmin();
    $groups = resolve(AdminNavigationOrganiser::class)->organise([
        NavigationGroup::make()->items([
            NavigationItem::make('Rota')->group('Staff')->sort(20)->url('/admin/rota'),
            NavigationItem::make('Boats')->group('Hire')->sort(12)->url('/admin/boats'),
            NavigationItem::make('Bookings')->group('Hire')->sort(11)->url('/admin/bookings'),
            NavigationItem::make('Skippers')->group('Hire')->sort(12)->parentItem('Boats')->url('/admin/skippers'),
            NavigationItem::make('Year')->group('2027')->sort(30)->url('/admin/year'),
            NavigationItem::make('Mail log')->group(NavigationGroupEnum::Developer)->url('/admin/mail-log'),
            NavigationItem::make('Menus')->group(NavigationGroupEnum::Website)->url('/admin/menus'),
        ]),
    ]);

    expect(organisedLabels($groups))->toBe([
        'Website' => ['Menus'],
        'Developer' => ['Mail log'],
        'Hire' => ['Bookings', 'Boats'],
        'Staff' => ['Rota'],
        2027 => ['Year'],
    ])->and(array_map(fn (NavigationGroup $group): bool => $group->isCollapsed(), $groups))->toBe([false, true, true, true, true])
        ->and(collect(collect($groups[2]->getItems())->last()?->getChildItems())->map(fn (NavigationItem $item): string => $item->getKey())->all())->toBe(['Skippers']);
});

it('shows a group registered under a short key by its label', function (): void {
    $groups = resolve(AdminNavigationOrganiser::class)->organise([
        NavigationGroup::make('Boat hire')->items([NavigationItem::make('Boats')->group('hire')->url('/admin/boats')]),
        NavigationGroup::make(HostNavigationGroup::Website->getLabel())->items([NavigationItem::make('Tides')->group('tides')->url('/admin/tides')]),
    ]);

    expect(organisedLabels($groups))->toBe(['Boat hire' => ['Boats'], 'Website (enum)' => ['Tides']]);
});

it('keeps an item reachable when its group has no name to show, or is one a Capell package used before', function (string $group, string $key, bool $onSettingsScreen): void {
    [$groups, $listed] = resolve(AdminNavigationOrganiser::class)->arrange([
        NavigationGroup::make()->items([NavigationItem::make('Lost item')->key($key)->group($group)->url('/admin/lost')]),
    ]);

    // Capell's own screens beyond the five in the Settings group are listed on the Settings screen.
    expect(organisedLabels($groups))->toBe(['Settings' => [$onSettingsScreen ? 'Settings' : 'Lost item']])
        ->and(array_map(fn (array $entry): string => $entry[1]->getKey(), $listed))->toBe($onSettingsScreen ? [$key] : []);
})->with([
    'blank' => ['  ', 'site.lost', false],
    'a key without its text' => ['capell-admin::navigation.group_monitoring', 'site.lost', false],
    'an earlier name' => ['Customers', 'Capell\\Example\\Lost', true],
]);

it('keeps core items in their fixed order and sorts package items by label, ignoring their sort numbers', function (): void {
    $groups = resolve(AdminNavigationOrganiser::class)->organise([
        NavigationGroup::make('Website')->items([
            NavigationItem::make('Tags')->group(NavigationGroupEnum::Website)->sort(-500)->url('/admin/tags'),
            NavigationItem::make('Media')->key(MediaResource::class)->group(NavigationGroupEnum::Website)->sort(9)->url('/admin/media'),
            NavigationItem::make('Articles')->group(NavigationGroupEnum::Website)->sort(2)->url('/admin/articles'),
            NavigationItem::make('Pages')->key(PageResource::class)->group(NavigationGroupEnum::Website)->sort(50)->url('/admin/pages'),
        ]),
    ]);

    expect(organisedLabels($groups)['Website'])->toBe(['Pages', 'Media', 'Articles', 'Tags']);
});

it('shows a replacement in the replaced item place and hides the replaced item only when the replacement is present', function (): void {
    CapellAdmin::replaceNavigationItem(MediaResource::class, 'package.media');
    $media = NavigationItem::make('Media')->key(MediaResource::class)->group(NavigationGroupEnum::Website)->url('/admin/media');
    $pages = NavigationItem::make('Pages')->key(PageResource::class)->group(NavigationGroupEnum::Website)->url('/admin/pages');
    $articles = NavigationItem::make('Articles')->group(NavigationGroupEnum::Website)->url('/admin/articles');

    $withReplacement = resolve(AdminNavigationOrganiser::class)->organise([NavigationGroup::make()->items([
        $articles,
        NavigationItem::make('Media manager')->key('package.media')->group(NavigationGroupEnum::Website)->url('/admin/media-manager'),
        $media,
        $pages,
    ])]);
    $withoutReplacement = resolve(AdminNavigationOrganiser::class)->organise([NavigationGroup::make()->items([$media, $pages])]);

    expect(organisedLabels($withReplacement)['Website'])->toBe(['Pages', 'Media manager', 'Articles'])
        ->and(organisedLabels($withoutReplacement)['Website'])->toBe(['Pages', 'Media']);
});

it('lists every item in a group beyond the core item limit', function (): void {
    config()->set('capell-admin.navigation.max_items_per_group', 3);
    $items = [];
    foreach (['A', 'B', 'C', 'D', 'E'] as $label) {
        $items[] = NavigationItem::make($label)->group(NavigationGroupEnum::Reports)->url('/admin/' . strtolower($label));
    }

    $groups = resolve(AdminNavigationOrganiser::class)->organise([NavigationGroup::make()->items($items)]);

    expect(collect($groups[0]->getItems())->map(fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()))->all())
        ->toBe(['A', 'B', 'C', 'D', 'E']);
});

it('keeps a child with no group of its own under its parent', function (): void {
    $groups = resolve(AdminNavigationOrganiser::class)->organise([
        NavigationGroup::make('Website')->items([NavigationItem::make('Articles')->key('test.articles')->group(NavigationGroupEnum::Website)->url('/admin/articles')]),
        NavigationGroup::make()->items([NavigationItem::make('Tags')->key('test.tags')->parentItem('Articles')->url('/admin/tags')]),
    ]);

    expect(organisedLabels($groups))->toBe(['Website' => ['Articles']])
        ->and(collect(collect($groups[0]->getItems())->first()?->getChildItems())->map(fn (NavigationItem $item): string => $item->getKey())->all())->toBe(['test.tags']);
});

it('folds the other groups into the four sidebar groups', function (): void {
    $groups = resolve(AdminNavigationOrganiser::class)->organise([
        NavigationGroup::make()->items([
            NavigationItem::make('Invoices')->group(NavigationGroupEnum::Business)->url('/admin/invoices'),
            NavigationItem::make('Forms')->group(NavigationGroupEnum::Marketing)->url('/admin/forms'),
            NavigationItem::make('Traffic')->group(NavigationGroupEnum::Reports)->url('/admin/traffic'),
            NavigationItem::make('Staff')->group(NavigationGroupEnum::Users)->url('/admin/staff'),
            NavigationItem::make('Menus')->group(NavigationGroupEnum::Website)->url('/admin/menus'),
        ]),
    ]);

    expect(organisedLabels($groups))->toBe([
        'Website' => ['Menus'],
        'Grow' => ['Forms', 'Invoices', 'Traffic'],
        'Settings' => ['Staff'],
    ]);
});

it('shows developer tools in their own group, only to super admins and people with developer tools on', function (): void {
    $items = fn (): array => [
        NavigationGroup::make()->items([
            NavigationItem::make('Mail log')->group(NavigationGroupEnum::Developer)->url('/admin/mail-log'),
            NavigationItem::make('Mail log held')->parentItem('Mail log')->url('/admin/mail-log/held'),
            NavigationItem::make('Settings tool')->group(NavigationGroupEnum::Settings)->url('/admin/tool'),
        ]),
    ];
    $labelsFor = fn (): array => organisedLabels(resolve(AdminNavigationOrganiser::class)->organise($items()));

    Role::findOrCreate('editor', 'web');
    test()->actingAsRole('editor');
    $editor = $labelsFor();

    // The super admin always sees the tools, with or without the switch.
    test()->actingAsAdmin();
    $superAdmin = $labelsFor();

    test()->actingAsRole('editor', [DeveloperTools::COLUMN => true]);
    $developer = $labelsFor();

    expect($editor)->toBe(['Settings' => ['Settings tool']])
        ->and($superAdmin)->toBe(['Settings' => ['Settings tool'], 'Developer' => ['Mail log']])
        ->and($developer)->toBe(['Settings' => ['Settings tool'], 'Developer' => ['Mail log']]);
});

it('produces no headings when nothing is visible', function (): void {
    expect(resolve(AdminNavigationOrganiser::class)->organise([]))->toBe([]);
});
