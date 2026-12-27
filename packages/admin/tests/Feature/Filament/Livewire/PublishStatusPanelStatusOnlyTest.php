<?php

declare(strict_types=1);

use Capell\Admin\Enums\PublishPanelStatusEnum;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Policies\PagePolicy;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Tests\Fixtures\Models\FlatPage;
use Capell\Admin\Tests\Fixtures\Publishing\SharedStatusRecordPolicy;
use Capell\Admin\Tests\Fixtures\Publishing\StatusOnlyRecord;
use Capell\Admin\Tests\Fixtures\Publishing\StatusPublishableRecord;
use Capell\Admin\Tests\Fixtures\Publishing\StatusPublishableRecordPolicy;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Schema::create('status_only_records', function (Blueprint $table): void {
        $table->id();
        $table->boolean('status')->default(true);
    });

    Gate::policy(StatusOnlyRecord::class, SharedStatusRecordPolicy::class);
});

function statusOnlyPanel(StatusOnlyRecord $record): Testable
{
    return Livewire::test(PublishStatusPanel::class, [
        'recordClass' => StatusOnlyRecord::class,
        'recordId' => $record->getKey(),
    ]);
}

it('renders a status-only panel and hides every publish action', function (): void {
    test()->actingAsAdmin();
    $record = StatusOnlyRecord::query()->create(['status' => true]);

    statusOnlyPanel($record)
        ->assertActionVisible('toggleStatus')
        ->assertActionHidden('publishNow')
        ->assertActionHidden('schedulePublish')
        ->assertActionHidden('setExpiry')
        ->assertActionHidden('revertToDraft')
        ->assertActionHidden('unpublish')
        ->assertActionHidden('cancelScheduledUnpublish');
});

it('toggles Active/Inactive on a status-only record', function (): void {
    test()->actingAsAdmin();
    $record = StatusOnlyRecord::query()->create(['status' => true]);

    statusOnlyPanel($record)->callAction('toggleStatus');

    expect($record->fresh()?->isEnabled())->toBeFalse();
});

it('shows an Active badge instead of a publish-status badge', function (): void {
    test()->actingAsAdmin();
    $record = StatusOnlyRecord::query()->create(['status' => true]);

    statusOnlyPanel($record)
        ->assertSee(__('capell-admin::publish_panel.status_active'))
        ->assertDontSee('Not published yet');
});

it('ignores a saved page with the same identifier as a non-page resource', function (): void {
    test()->actingAsAdmin();
    $record = StatusOnlyRecord::query()->create(['status' => true]);
    $component = statusOnlyPanel($record)->instance();
    $view = $component->viewData;
    $record->update(['status' => false]);

    $component->refreshAfterPageSaved((int) $record->getKey());

    expect($component->viewData)->toBe($view)
        ->and($component->viewData->isEnabled())->toBeTrue();
});

function createStatusPublishableRecords(): void
{
    Schema::create('status_publishable_records', function (Blueprint $table): void {
        $table->id();
        $table->boolean('status')->default(true);
        $table->dateTime('visible_from')->nullable();
        $table->dateTime('visible_until')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    Gate::policy(StatusPublishableRecord::class, StatusPublishableRecordPolicy::class);
}

it('shows a record that is not a page as published once its editor publishes it, without a reload', function (): void {
    test()->actingAsAdmin();
    createStatusPublishableRecords();
    $record = StatusPublishableRecord::query()->create(['status' => true, 'visible_from' => PagePublishSentinel::draftValue()]);
    $panel = Livewire::test(PublishStatusPanel::class, ['recordClass' => StatusPublishableRecord::class, 'recordId' => $record->getKey()])
        ->assertSee(PublishPanelStatusEnum::draft->getLabel());

    $record->update(['visible_from' => now()->subMinute()]);

    $panel->dispatch('page-editor-saved', pageId: (int) $record->getKey(), recordClass: StatusPublishableRecord::class)
        ->assertSee(PublishPanelStatusEnum::published->getLabel())
        ->assertDontSee(__('capell-admin::publish_panel.summary_not_live'));
});

it('shows one status for a record that is both publishable and statusable', function (bool $enabled, string $shown, string $absent): void {
    test()->actingAsAdmin();
    createStatusPublishableRecords();
    $record = StatusPublishableRecord::query()->create(['status' => $enabled, 'visible_from' => now()->subDay()]);

    $panel = Livewire::test(PublishStatusPanel::class, ['recordClass' => StatusPublishableRecord::class, 'recordId' => $record->getKey()])
        ->assertSee($shown)
        ->assertActionVisible('toggleStatus');

    // The row with its date reads "Published on" while the record is switched off; that is no second status.
    expect(str_replace(__('capell-admin::publish_panel.published_on'), '', $panel->html()))->not->toContain($absent);

    $panel->callAction('toggleStatus');

    expect($record->fresh()?->isEnabled())->toBe(! $enabled);
})->with([
    'enabled' => [true, 'Published', 'Active'],
    'disabled' => [false, 'Inactive', 'Published'],
]);

it('publishes a kind of record that has no history, such as a menu, where missing attributes are an error', function (): void {
    test()->actingAsAdmin();
    createStatusPublishableRecords();
    $record = StatusPublishableRecord::query()->create(['status' => true, 'visible_from' => PagePublishSentinel::draftValue()]);
    expect(Model::preventsAccessingMissingAttributes())->toBeTrue();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => StatusPublishableRecord::class, 'recordId' => $record->getKey()])
        ->callAction('publishNow')
        ->assertSee(PublishPanelStatusEnum::published->getLabel());

    expect($record->fresh()?->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});

it('leaves the publish buttons to the form of everything that is edited as a page, such as an article', function (): void {
    test()->actingAsAdmin();
    createStatusPublishableRecords();
    Gate::policy(FlatPage::class, PagePolicy::class);
    $page = FlatPage::query()->whereKey(Page::factory()->createOne(['visible_from' => PagePublishSentinel::draftValue()])->getKey())->sole();
    $record = StatusPublishableRecord::query()->create(['status' => true, 'visible_from' => PagePublishSentinel::draftValue()]);

    $panelOf = static fn (Model $shown): Testable => Livewire::test(PublishStatusPanel::class, ['recordClass' => $shown::class, 'recordId' => $shown->getKey()]);

    expect($panelOf($page)->instance()->isPage())->toBeTrue()
        ->and($panelOf($page)->instance()->showsActionBar())->toBeFalse()
        ->and($panelOf($record)->instance()->showsActionBar())->toBeTrue();
});
