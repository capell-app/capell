<?php

declare(strict_types=1);

use Capell\Admin\Actions\Activity\BuildActivityRevertWarningAction;
use Capell\Admin\Actions\Activity\RevertActivityAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(CreatesAdminUser::class)->group('admin');

beforeEach(function (): void {
    test()->actingAsAdmin();

    $this->page = Page::factory()->createOne(['visible_from' => now()->subWeek(), 'visible_until' => null]);
    Translation::factory()->translatable($this->page)->language($this->page->site->language)->slug('boats')->createOne(['title' => 'Boats']);
    defer()->invoke();
    RecordPageVersionAction::run($this->page->refresh(), PageVersionSource::Edit);
    $this->travel(1)->minutes();

    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->callAction('unpublishPage')
        ->assertHasNoActionErrors();

    $this->unpublish = Activity::query()
        ->where('subject_type', $this->page->getMorphClass())
        ->where('subject_id', $this->page->getKey())
        ->with(['causer', 'subject'])
        ->latest('id')
        ->get()
        ->firstOrFail(fn (Activity $activity): bool => array_key_exists('visible_from', ActivityLogCompat::attributeValues($activity, 'old')));
});

it('makes the page visible again when Unpublish is reverted', function (): void {
    expect($this->page->refresh()->isPending())->toBeTrue();

    $result = RevertActivityAction::run($this->unpublish);

    expect($result->messageKey)->toBe('capell-admin::event-sourcing.rollback_done')
        ->and($this->page->refresh()->isPending())->toBeFalse()
        ->and($this->page->visible_from?->isPast())->toBeTrue();
});

it('says before the revert that visitors will see the page again', function (): void {
    expect(BuildActivityRevertWarningAction::run($this->unpublish))->toBe(__('capell-admin::activity.revert_shows_page'));

    RevertActivityAction::run($this->unpublish);

    expect(BuildActivityRevertWarningAction::run($this->unpublish->refresh()->unsetRelation('subject')))->toBeNull();
});
