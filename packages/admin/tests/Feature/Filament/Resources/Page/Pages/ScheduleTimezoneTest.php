<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-10 12:00', 'UTC'));
});

function pageInZone(string $zone, DateTimeInterface $visibleFrom): Page
{
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => $visibleFrom]);
    config()->set('capell-admin.dashboard.work_first.site_timezones', [$page->site->uuid => $zone]);

    return $page;
}

it('says which time zone a publish date is in before it is saved, and publishes at that moment', function (string $zone, string $typed, string $stored, array $explained): void {
    $page = pageInZone($zone, PagePublishSentinel::draftValue());

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->mountAction('schedulePublish');
    $editor->assertMountedActionModalSee($zone);

    $editor->fillForm(['publish_at' => $typed]);
    foreach ($explained as $words) {
        $editor->assertMountedActionModalSee($words);
    }

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    $editor->callMountedAction()->assertHasNoFormErrors();

    expect($page->refresh()->visible_from?->utc()->format('Y-m-d H:i'))->toBe($stored);
})->with([
    'summer time' => ['Europe/London', '2027-06-12 09:00', '2027-06-12 08:00', ['Saturday 12 June 2027, 09:00 (Europe/London, UTC+01:00)']],
    'winter time' => ['Europe/London', '2027-02-12 09:00', '2027-02-12 09:00', ['09:00 (Europe/London, UTC+00:00)']],
    'a site in UTC' => ['UTC', '2027-06-12 09:00', '2027-06-12 09:00', ['09:00 (UTC)']],
    'a time the clocks skip' => ['Europe/London', '2027-03-28 01:30', '2027-03-28 01:30', ['02:30 (Europe/London, UTC+01:00)', 'there is no 01:30 that day. 02:30 is used instead.']],
    'a time that comes round twice' => ['Europe/London', '2027-10-31 01:30', '2027-10-31 00:30', ['01:30 (Europe/London, UTC+01:00)', '01:30 comes round twice. The first one is used.']],
    'a time that comes round twice west of Greenwich' => ['America/New_York', '2027-11-07 01:15', '2027-11-07 05:15', ['01:15 (America/New_York, UTC-04:00)', '01:15 comes round twice. The first one is used.']],
]);

it('does not mention the clocks around a change that leaves the time alone', function (string $typed): void {
    $page = pageInZone('Europe/London', PagePublishSentinel::draftValue());

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction('schedulePublish')
        ->fillForm(['publish_at' => $typed])
        ->assertMountedActionModalSee('Europe/London')
        ->assertMountedActionModalDontSee('The clocks');
})->with(['2027-03-28 00:59', '2027-03-28 02:00', '2027-10-31 00:59', '2027-10-31 02:00']);

it('refuses only a time that has passed in the site time zone', function (string $zone, string $passed, string $upcoming): void {
    $page = pageInZone($zone, PagePublishSentinel::draftValue());

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('schedulePublish', data: ['publish_at' => $passed])
        ->assertHasFormErrors(['publish_at'])
        ->assertMountedActionModalSee('Choose a time that has not passed.');

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('schedulePublish', data: ['publish_at' => $upcoming])
        ->assertHasNoFormErrors();

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::scheduled);
})->with([
    // It is 12:00 UTC: 07:00 in New York and 21:00 in Tokyo.
    'behind UTC' => ['America/New_York', '2027-01-10 06:30', '2027-01-10 08:00'],
    'ahead of UTC' => ['Asia/Tokyo', '2027-01-10 20:30', '2027-01-10 21:30'],
]);

it('reads the same time back wherever the schedule is shown', function (): void {
    $page = pageInZone('Europe/London', CarbonImmutable::parse('2027-06-12 08:00', 'UTC'));
    $shown = '12 Jun 2027, 09:00 (Europe/London, UTC+01:00)';

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertSee($shown)
        ->mountAction('schedulePublish')
        ->assertMountedActionModalSee('Saturday 12 June 2027, 09:00 (Europe/London, UTC+01:00)');

    expect(resolve(PageTableStatusResolver::class)->resolve($page->load('site'))->tooltip)
        ->toBe('Publishes 12 June 2027, 09:00 (Europe/London, UTC+01:00).');
});

it('schedules an unpublish in the site time zone from the editor and the panel', function (string $component): void {
    $page = pageInZone('Europe/London', now()->subDay());
    $parameters = $component === EditPage::class ? ['record' => $page->getRouteKey()] : ['recordClass' => Page::class, 'recordId' => $page->getKey()];

    Livewire::test($component, $parameters)
        ->mountAction('scheduleUnpublish')
        ->assertMountedActionModalSee('Europe/London, UTC+00:00')
        ->set('mountedActions.0.data.unpublish_at', '2027-06-12 09:00')
        ->assertMountedActionModalSee('09:00 (Europe/London, UTC+01:00)')
        ->callMountedAction();

    expect($page->refresh()->visible_until?->utc()->format('Y-m-d H:i'))->toBe('2027-06-12 08:00');
})->with([
    'editor' => [EditPage::class],
    'panel' => [PublishStatusPanel::class],
]);

it('schedules several pages in the time zone their site uses', function (): void {
    $page = pageInZone('Europe/London', PagePublishSentinel::draftValue());

    Livewire::withoutLazyLoading()->test(ListPages::class)
        ->mountTableBulkAction('bulk-schedule-pages', [$page])
        ->fillForm(['publish_at' => '2027-06-12 09:00'])
        ->assertMountedActionModalSee('09:00 (Europe/London, UTC+01:00)')
        ->callMountedTableBulkAction()
        ->assertHasNoFormErrors();

    expect($page->refresh()->visible_from?->utc()->format('Y-m-d H:i'))->toBe('2027-06-12 08:00');
});

it('asks for every publishing date with the picker that names its time zone', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 6) . '/src', FilesystemIterator::SKIP_DOTS));
    $plain = [];

    foreach ($files as $file) {
        if ($file->getExtension() === 'php' && preg_match('/(?<!Schedule)DateTimePicker::make\(\'(?:un)?publish_at\'\)/', (string) file_get_contents($file->getPathname())) === 1) {
            $plain[] = $file->getFilename();
        }
    }

    expect($plain)->toBe([]);
});

it('lets an owner choose the time zone on the site form, over the one in the configuration', function (): void {
    $page = pageInZone('America/New_York', PagePublishSentinel::draftValue());
    $site = $page->site;
    $form = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertFormFieldExists('admin.timezone', static fn (Select $field): bool => $field->getPlaceholder() === 'Not chosen: America/New York is used');

    $form->fillForm(['admin.timezone' => 'Europe/London'])->call('save')->assertHasNoFormErrors();

    expect($site->refresh()->admin)->toHaveKey('timezone', 'Europe/London')
        ->and(ScheduleTime::zoneForSite($site))->toBe('Europe/London');

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->mountAction('schedulePublish')->assertMountedActionModalSee('Europe/London');
    $editor->fillForm(['publish_at' => '2027-07-01 09:00'])->callMountedAction()->assertHasNoErrors();

    expect($page->refresh()->visible_from?->utc()->format('Y-m-d H:i'))->toBe('2027-07-01 08:00');

    $form->fillForm(['admin.timezone' => null])->call('save')->assertHasNoFormErrors();
    expect(ScheduleTime::zoneForSite($site->refresh()))->toBe('America/New_York');

    $form->fillForm(['admin.timezone' => 'Mars/Base'])->call('save')->assertHasFormErrors(['admin.timezone']);
});
