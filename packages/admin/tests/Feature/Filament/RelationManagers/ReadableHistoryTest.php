<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Activity\NamesChangedFields;
use Capell\Admin\Data\Activity\ActivityChangedFieldData;
use Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager;
use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Support\Activity\Readable\ChangedValue;
use Capell\Admin\Support\Activity\Readable\ReadableChanges;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(CreatesAdminUser::class)
    ->group('admin');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @param  array<string, mixed>  $translation
 * @param  array<string, mixed>  $page
 */
function pageWithReadableHistory(array $translation = [], array $page = []): Page
{
    $record = Page::factory()->createOne(['meta' => [], ...$page]);
    Translation::factory()->translatable($record)->language(Language::factory()->createOne())
        ->create(['title' => 'Opening times', 'content' => '<p>We are open every day.</p>', 'meta' => [], ...$translation]);
    recordReadableVersion($record);

    return $record;
}

function recordReadableVersion(Page $page): PageRevision
{
    $page->load(['translations', 'pageUrls']);
    $page->save();

    return PageRevision::query()->where('page_uuid', $page->uuid)->orderByDesc('version')->firstOrFail();
}

function readableHistory(Page $page): Testable
{
    return Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class])->assertSuccessful();
}

/** The part of the open window an editor reads before opening the technical details. */
function readableModal(Testable $history): string
{
    $html = (string) $history->instance()->getMountedAction()?->getModalContent()?->toHtml();

    return str($html)->before('data-technical-changes')->toString();
}

it('says only what the editor changed after a save through the form', function (): void {
    $page = pageWithReadableHistory();
    $first = PageRevision::query()->where('page_uuid', $page->uuid)->orderByDesc('version')->firstOrFail();
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful();
    $key = array_key_first($form->get('data.translations'));
    $form->set('data.translations.' . $key . '.content', '<p>We are open every day. We close at noon on Sunday.</p>')
        ->call('save')
        ->assertHasNoFormErrors();

    $latest = PageRevision::query()->where('page_uuid', $page->uuid)->orderByDesc('version')->firstOrFail();
    $history = readableHistory($page->refresh())
        ->assertTableColumnStateSet('summary', __('capell-admin::event-sourcing.changed_fields', ['fields' => 'Content']), $latest)
        ->mountAction(TestAction::make('compare')->table($latest));

    expect($latest->version)->toBeGreaterThan($first->version);

    $changes = readableModal($history);

    expect($changes)->toContain('Content', 'We close at noon on Sunday.')
        ->and($changes)->not->toContain('&lt;p&gt;')
        ->and($changes)->not->toContain('Meta')
        ->and(substr_count($changes, 'data-change'))->toBe(1);

    $question = readableModal(readableHistory($page->refresh())->mountAction(TestAction::make('rollback')->table($first)));

    expect(substr_count($question, 'data-change'))->toBe(1)
        ->and($question)->toContain(__('capell-admin::event-sourcing.restore_now'), __('capell-admin::event-sourcing.restore_after'));
});

it('counts a key that was missing and is now empty as no change', function (mixed $empty): void {
    $page = pageWithReadableHistory();
    $page->forceFill(['meta' => ['canonical_page_id' => $empty, 'presentation' => ['alignment' => $empty]]]);

    $version = recordReadableVersion($page);

    $history = readableHistory($page)
        ->assertTableColumnStateSet('summary', __('capell-admin::event-sourcing.no_visible_change'), $version)
        ->mountAction(TestAction::make('compare')->table($version))
        ->assertMountedActionModalSee(__('capell-admin::event-sourcing.no_visible_change'))
        ->assertMountedActionModalDontSee(__('capell-admin::event-sourcing.technical_details'));

    expect(readableModal($history))->not->toContain('data-change');
})->with(['null' => [null], 'an empty list' => [[]], 'an empty text' => [''], 'an empty paragraph' => ['<p></p>']]);

it('marks the changed words and cuts long text round them', function (): void {
    $before = implode(' ', array_map(static fn (int $word): string => 'word' . $word, range(1, 200)));
    $page = pageWithReadableHistory(['content' => '<p>' . $before . '</p>']);
    $page->translations()->sole()->forceFill(['content' => '<p>' . str_replace('word100 ', 'lunch ', $before) . '</p>'])->save();
    $version = recordReadableVersion($page);

    $changes = readableModal(readableHistory($page)->mountAction(TestAction::make('compare')->table($version)));

    expect($changes)->toMatch('~<del[^>]*>word100</del\s*>~')
        ->and($changes)->toMatch('~<ins[^>]*>lunch</ins\s*>~')
        ->and($changes)->toContain('word99', 'word101', '…')
        ->and($changes)->not->toContain('word1 ')
        ->and($changes)->not->toContain('word200');
});

it('escapes words that look like a tag', function (): void {
    $page = pageWithReadableHistory();
    $page->translations()->sole()->forceFill(['content' => '<p>Use &lt;script&gt;alert(1)&lt;/script&gt; here</p>'])->save();
    $version = recordReadableVersion($page);

    expect(readableModal(readableHistory($page)->mountAction(TestAction::make('compare')->table($version))))->not->toContain('<script>');
});

it('says when only the formatting of a text changed', function (): void {
    $page = pageWithReadableHistory();
    $page->translations()->sole()->forceFill(['content' => '<p>We are <strong>open</strong> every day.</p>'])->save();
    $version = recordReadableVersion($page);

    readableHistory($page)
        ->mountAction(TestAction::make('compare')->table($version))
        ->assertMountedActionModalSee(__('capell-admin::event-sourcing.formatting_changed'));
});

it('writes dates as what they do', function (): void {
    $page = pageWithReadableHistory();
    $until = CarbonImmutable::parse('2031-12-25 09:00');
    $page->forceFill(['visible_until' => $until]);
    $hidden = recordReadableVersion($page);
    $page->forceFill(['visible_until' => null]);
    $shown = recordReadableVersion($page);

    readableHistory($page)
        ->assertTableColumnStateSet('summary', __('capell-admin::event-sourcing.hidden_from', ['date' => DisplayDate::dateTime($until)]), $hidden)
        ->assertTableColumnStateSet('summary', __('capell-admin::event-sourcing.no_end_date'), $shown);
});

it('puts words first, then settings, and names records instead of numbers', function (): void {
    $parent = Page::factory()->createOne(['name' => 'Visit us']);
    $page = pageWithReadableHistory(page: ['site_id' => $parent->site_id]);
    $page->forceFill(['name' => 'Times', 'parent_id' => $parent->getKey(), 'admin' => ['pinned' => true]]);
    $page->translations()->sole()->forceFill(['title' => 'Hours', 'meta' => ['summary' => 'When to come', 'description' => 'For search']])->save();
    $version = recordReadableVersion($page);

    $history = readableHistory($page)->mountAction(TestAction::make('compare')->table($version));
    $changes = readableModal($history);
    $positions = array_map(static fn (string $label): int|false => strpos($changes, '>' . $label . '<'), [
        __('capell-admin::form.title'),
        __('capell-admin::form.summary'),
        __('capell-admin::form.name'),
        __('capell-admin::form.parent_page'),
        __('capell-admin::form.meta_description.label'),
    ]);
    $sorted = $positions;
    sort($sorted);

    expect($positions)->not->toContain(false)
        ->and($positions)->toBe($sorted)
        ->and($changes)->toContain('Visit us');

    $history->assertMountedActionModalSee([__('capell-admin::event-sourcing.technical_details'), 'Pinned']);
});

it('names the language only when the record has more than one', function (): void {
    $page = pageWithReadableHistory();
    $page->translations()->sole()->forceFill(['title' => 'Hours'])->save();
    $single = recordReadableVersion($page);
    $german = Language::factory()->createOne(['name' => 'Deutsch']);
    $translation = Translation::factory()->translatable($page)->language($german)->create(['title' => 'Zeiten', 'content' => '<p>Offen</p>', 'meta' => []]);
    recordReadableVersion($page);
    $translation->forceFill(['title' => 'Öffnungszeiten'])->save();
    $second = recordReadableVersion($page);

    readableHistory($page)
        ->assertTableColumnStateSet('summary', __('capell-admin::event-sourcing.changed_fields', ['fields' => 'Title']), $single)
        ->assertTableColumnStateSet('summary', __('capell-admin::event-sourcing.changed_fields', ['fields' => 'Title (Deutsch)']), $second);
});

it('uses the names a package gives its fields and reads the others sensibly', function (): void {
    app()->bind('test.changed-field-names', fn (): NamesChangedFields => new class implements NamesChangedFields
    {
        public function changedFieldNames(string $modelClass): array
        {
            return $modelClass === Page::class ? ['translations.meta.strapline' => 'Hero text', 'meta.show_strapline' => 'Show the hero'] : [];
        }
    });
    app()->tag(['test.changed-field-names'], NamesChangedFields::TAG);

    $page = pageWithReadableHistory(page: ['meta' => ['footer_style' => 'plain']]);
    $page->forceFill(['meta' => ['footer_style' => 'dark', 'show_strapline' => true, 'widget_reference_id' => 12]]);
    $page->translations()->sole()->forceFill(['title' => 'Hours', 'meta' => ['strapline' => '<p>Come in</p>', 'side_note' => 'Bring your own cup']])->save();
    $version = recordReadableVersion($page);

    $history = readableHistory($page)->mountAction(TestAction::make('compare')->table($version));
    $changes = readableModal($history);

    expect($changes)->toContain('Hero text', 'Come in', 'Show the hero', 'Side note', 'Bring your own cup', 'Footer style')
        ->and($changes)->not->toContain('Widget reference');
    $history->assertMountedActionModalSee('Widget reference');
});

it('says which section changed instead of the fields nobody named in it', function (): void {
    // Bug caught: "Home url, Items, Cta url and 2 more changed" for a page that keeps its own navigation.
    app()->bind('test.section-field-names', fn (): NamesChangedFields => new class implements NamesChangedFields
    {
        public function changedFieldNames(string $modelClass): array
        {
            return ['meta.starter.navigation.brand' => 'Name in the menu'];
        }
    });
    app()->tag(['test.section-field-names'], NamesChangedFields::TAG);

    $navigation = static fn (string $word): array => [
        'brand' => $word . ' Café',
        'homeUrl' => '/' . $word,
        'items' => [['label' => $word . ' menu', 'url' => '/menu']],
        'ctaUrl' => '/book-' . $word,
        'button' => ['label' => 'Book ' . $word],
    ];
    $page = pageWithReadableHistory(page: ['meta' => ['starter' => ['navigation' => $navigation('harbour')]]]);
    $page->forceFill(['meta' => ['starter' => ['navigation' => $navigation('garden')]]]);

    $version = recordReadableVersion($page);

    $history = readableHistory($page)
        ->assertTableColumnStateSet('summary', __('capell-admin::event-sourcing.changed_fields', ['fields' => 'Name in the menu and Navigation']), $version)
        ->mountAction(TestAction::make('compare')->table($version));
    $changes = readableModal($history);

    expect($changes)->toContain('Name in the menu', 'garden', 'Navigation')
        ->and($changes)->not->toContain('Home url')
        ->and($changes)->not->toContain('Cta url')
        ->and($changes)->not->toContain('Items')
        ->and($changes)->not->toContain('Starter');
    $history->assertMountedActionModalSee(['Home url', '/garden', 'Cta url']);
});

it('reads a change to a site the same way', function (): void {
    $site = Site::factory()->createOne(['name' => 'Harbour Café']);
    Activity::query()->delete();
    activity()->performedOn($site)->event('updated')->withProperties([
        'old' => ['name' => 'Harbour', 'meta' => ['phone' => '01234']],
        'attributes' => ['name' => 'Harbour Café', 'meta' => ['phone' => '05678', 'fax' => null]],
    ])->log('updated');

    $html = (string) Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $site, 'pageClass' => EditSite::class])
        ->html();
    $changes = str($html)->before('data-technical-changes')->toString();

    expect($changes)->toContain(__('capell-admin::form.name'), 'Harbour', __('capell-admin::form.phone'), '05678')
        ->and(substr_count($changes, 'data-change'))->toBe(2)
        ->and($html)->toContain('Phone number changed')
        ->and($changes)->not->toContain('Fax');
});

it('does not take markup without words for nothing when it loads, links to or is told something', function (string $markup): void {
    $value = resolve(ChangedValue::class);

    expect($value->isEmpty($markup))->toBeFalse()
        ->and($value->isSame('<p></p>', $markup))->toBeFalse();
})->with([
    'a script from an address' => ['<script src="https://one.example/a.js"></script>'],
    'a tag for the head of the page' => ['<meta name="robots" content="noindex">'],
    'a block that is told an address' => ['<div data-url="https://one.example/book"></div>'],
    'a link round nothing' => ['<p><a href="https://one.example"></a></p>'],
    'a picture' => ['<p><img src="/storage/harbour.jpg" alt=""></p>'],
]);

it('still takes paragraphs without words for nothing, whatever their alignment', function (string $markup): void {
    expect(resolve(ChangedValue::class)->isEmpty($markup))->toBeTrue();
})->with([
    'an empty paragraph' => ['<p></p>'],
    'a line break' => ['<p><br /></p>'],
    'a centred space' => ['<p style="text-align: center">&nbsp;</p>'],
    'a heading and a list' => ['<h2></h2> <ul><li></li></ul>'],
]);

it('does not call it a change when the same categories keep their order under other numbers', function (): void {
    $fields = [new ActivityChangedFieldData(
        path: 'terms',
        beforeValue: [['term_id' => 5, 'position' => 0]],
        afterValue: [['term_id' => 5, 'position' => 1]],
        status: 'changed',
        reversible: true,
    )];

    $readable = resolve(ReadableChanges::class)->from($fields, Page::class);

    expect($readable->changes)->toBe([])->and($readable->technical)->toBe([]);
});

it('names the library picture a version had, only to somebody who may see it', function (): void {
    LibraryPicture::install();
    $page = Page::factory()->createOne();
    Media::factory()->model($page)->createOne(['name' => 'Another picture with this number']);
    $picture = LibraryPicture::query()->create(['id' => Media::query()->max('id'), 'path' => 'lighthouse.jpg', 'name' => 'Lighthouse']);

    Gate::before(static fn (mixed $user, string $ability, array $arguments): ?bool => ($arguments[0] ?? null) instanceof LibraryPicture ? true : null);
    expect((new ChangedValue)->text('meta.image_id', $picture->getKey()))->toBe('Lighthouse');

    $this->app->forgetInstance(GateContract::class);
    Gate::clearResolvedInstances();
    Gate::before(static fn (mixed $user, string $ability, array $arguments): ?bool => ($arguments[0] ?? null) instanceof LibraryPicture ? false : null);
    expect((new ChangedValue)->text('meta.image_id', $picture->getKey()))->not->toContain('Lighthouse')->not->toContain('Another picture');
});
