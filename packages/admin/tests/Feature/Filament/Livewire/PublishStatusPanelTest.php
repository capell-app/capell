<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Pages\ResolvePageSavingAction;
use Capell\Admin\Contracts\Extenders\PublishPanelExtender;
use Capell\Admin\Data\PagePublishStateData;
use Capell\Admin\Data\Pages\PublishPanelViewData;
use Capell\Admin\Enums\PublishPanelStatusEnum;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\Translator;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

require_once dirname(__DIR__, 6) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class);

function panelPagePermission(string $affix): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(
        affix: $affix,
        separator: $permissions->separator,
        subject: 'Page',
        case: $permissions->case,
    );
}

function panelFor(Page $page): Testable
{
    return Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()]);
}

it('checks a copy staged for review where its translations and addresses are', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $workspace = new class
    {
        public bool $isOpen = false;

        public function stageForReview(): bool
        {
            return false;
        }

        public function runForRecordKey(string $modelClass, int|string $key, callable $callback): mixed
        {
            $wasOpen = $this->isOpen;
            $this->isOpen = true;

            try {
                return $callback();
            } finally {
                $this->isOpen = $wasOpen;
            }
        }
    };
    app()->instance(PageReviewGuard::HANDLER, $workspace);
    $panel = panelFor($page)->instance();
    $checkedOutside = [];
    DB::listen(function (QueryExecuted $query) use ($workspace, &$checkedOutside): void {
        if (! $workspace->isOpen && preg_match('/from [`"](translations|page_urls)[`"]/', $query->sql) === 1) {
            $checkedOutside[] = $query->sql;
        }
    });

    unset($panel->readiness, $panel->blockers);

    expect($panel->blockers())->toBe([])
        ->and($panel->readiness()->blockingCheckIds)->toBe([])
        ->and($checkedOutside)->toBe([]);
});

it('reports the published status for a live page', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    $status = panelFor($page)->instance()->viewData()->status;

    expect($status)->toBe(PublishPanelStatusEnum::published);
});

it('reports the scheduled status for a future publish date within the sentinel boundary', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->addWeek()]);

    expect(panelFor($page)->instance()->viewData()->status)->toBe(PublishPanelStatusEnum::scheduled);
});

it('reports the draft status for the far-future sentinel, not scheduled', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => PagePublishSentinel::draftValue()]);

    expect(panelFor($page)->instance()->viewData()->status)->toBe(PublishPanelStatusEnum::draft);
});

it('reports the expired status for a past unpublish date', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subMonth(), 'visible_until' => now()->subDay()]);

    expect(panelFor($page)->instance()->viewData()->status)->toBe(PublishPanelStatusEnum::expired);
});

it('publishes immediately via the publishNow action', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => PagePublishSentinel::draftValue()]);

    panelFor($page)->callAction('publishNow');

    expect($page->fresh()->isPending())->toBeFalse()
        ->and($page->fresh()->visible_from?->isFuture())->toBeFalse();
});

it('asks before publishing now and says what visitors will see', function (): void {
    // Catches: a one-click publish on the panel that goes live without saying the record becomes visible.
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => PagePublishSentinel::draftValue()]);

    $action = panelFor($page)->instance()->publishNowAction();

    expect($action->isConfirmationRequired())->toBeTrue()
        ->and($action->getModalHeading())->toBe(__('capell-admin::publish_panel.publish_now_heading'))
        ->and($action->getModalDescription())->toBe(__('capell-admin::publish_panel.publish_now_description'));
});

it('schedules a future publish via the schedulePublish action', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay()]);
    $when = now()->addWeek()->startOfMinute();

    panelFor($page)->callAction('schedulePublish', ['publish_at' => $when->toDateTimeString()]);

    expect($page->fresh()->visible_from?->isFuture())->toBeTrue();
});

it('brings an unpublished page back on a chosen day', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subWeek(), 'visible_until' => now()->subDay()]);
    $when = now()->addWeek()->startOfMinute();

    panelFor($page)
        ->callAction('schedulePublish', ['publish_at' => $when->toDateTimeString()]);

    $page->refresh();

    expect($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::scheduled)
        ->and($page->visible_from?->toDateTimeString())->toBe($when->toDateTimeString())
        ->and($page->visible_until)->toBeNull();
});

it('reverts to draft via the revertToDraft action', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    panelFor($page)->callAction('revertToDraft');

    expect(PagePublishSentinel::isDraftValue($page->fresh()->visible_from))->toBeTrue();
});

it('unpublishes a live page via the unpublish action', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    panelFor($page)->callAction('unpublish');

    expect($page->fresh()->isExpired())->toBeTrue();
});

it('explains the different outcomes of unpublishing and moving a live page back to draft', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    $unpublish = panelFor($page)->mountAction('unpublish')->instance()->getMountedAction()?->getModalDescription();
    $draft = panelFor($page)->mountAction('revertToDraft')->instance()->getMountedAction()?->getModalDescription();

    expect($unpublish)->toBe(__('capell-admin::message.unpublish_page_confirmation'))
        ->and($draft)->toBe(__('capell-admin::publish_panel.switch_to_draft_confirmation'))
        ->and($unpublish)->not->toBe($draft);
});

it('shows unpublish only for live pages', function (): void {
    test()->actingAsAdmin();
    $live = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $expired = Page::factory()->create(['visible_from' => now()->subWeek(), 'visible_until' => now()->subDay()]);

    panelFor($live)->assertActionVisible('unpublish');
    panelFor($expired)->assertActionHidden('unpublish');
});

it('shows cancel scheduled unpublish only when a future unpublish date is set', function (): void {
    test()->actingAsAdmin();
    $scheduled = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => now()->addWeek()]);
    $live = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    panelFor($scheduled)->assertActionVisible('cancelScheduledUnpublish');
    panelFor($live)->assertActionHidden('cancelScheduledUnpublish');
});

it('cancels a scheduled unpublish via the cancelScheduledUnpublish action', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => now()->addWeek()]);

    panelFor($page)->callAction('cancelScheduledUnpublish');

    expect($page->fresh()->visible_until)->toBeNull();
});

it('changes a scheduled unpublish date via the setExpiry action', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => now()->addDay()]);
    $when = now()->addWeek()->startOfMinute();

    panelFor($page)->callAction('setExpiry', ['unpublish_at' => $when->toDateTimeString()]);

    expect($page->fresh()->visible_until?->equalTo($when))->toBeTrue();
});

it('hides every management action from a user who cannot update the page', function (): void {
    Permission::findOrCreate(panelPagePermission('update'));
    Permission::findOrCreate(panelPagePermission('view_any'));
    Permission::findOrCreate(panelPagePermission('view'));
    $page = Page::factory()->create(['visible_from' => now()->subDay()]);
    $user = test()->createUserWithPermission(panelPagePermission('view'));
    $user->assignedSiteIds = collect([(int) $page->site_id]);

    test()->actingAs($user);

    panelFor($page)
        ->assertActionHidden('publishNow')
        ->assertActionHidden('unpublish')
        ->assertActionHidden('revertToDraft')
        ->assertActionHidden('scheduleUnpublish');
});

it('refreshes the existing panel when its parent saves and then publishes from the panel without a reload', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->hasSiteDomains()->create();
    // A site whose default language has a domain, so the publishing readiness report finds no blocker.
    $site->update(['language_id' => $site->siteDomains->first()->language_id]);

    $page = Page::factory()->site($site)->home()->create([
        'visible_from' => PagePublishSentinel::draftValue(),
        'visible_until' => null,
    ]);
    foreach ($site->siteDomains as $domain) {
        $page->translations()->save(Translation::factory()->make([
            'language_id' => $domain->language_id,
            'title' => 'First page',
        ]));
    }

    $panel = panelFor($page);
    $componentId = $panel->instance()->getId();
    expect($panel->instance()->viewData->isDraft())->toBeTrue();
    $panel->assertDontSeeHtml('data-publish-blockers')
        ->assertDontSee('Ready to publish')
        // The badge beside the page's name says that already.
        ->assertDontSee(__('capell-admin::publish_panel.summary_not_live'));

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertDispatched('page-editor-saved', pageId: (int) $page->getKey());

    expect($page->refresh()->publishVisibilityState()->value)->toBe('draft');
    $panel->dispatch('page-editor-saved', pageId: (int) $page->getKey())
        ->assertDontSeeHtml('data-publish-blockers')
        ->callAction('publishNow')
        ->assertDontSeeHtml('data-publish-summary')
        ->assertSee(__('capell-admin::publish_panel.published_label'))
        ->assertDontSee(__('capell-admin::publish_panel.summary_not_live'));
    expect($page->refresh()->publishVisibilityState()->value)->toBe('published');
    expect($panel->instance()->getId())->toBe($componentId)
        ->and($panel->instance()->viewData->isLive())->toBeTrue()
        ->and($panel->instance()->readiness->publicEligible)->toBeTrue();
});

it('invalidates every computed projection for a matching saved page', function (): void {
    test()->actingAsAdmin();
    $extender = new class implements PublishPanelExtender
    {
        #[Override]
        public function extendPanel(PagePublishStateData $state): string
        {
            return $state->isDraft ? 'Draft extension' : 'Live extension';
        }
    };
    app()->instance('saved-page-panel-extender', $extender);
    app()->tag('saved-page-panel-extender', PublishPanelExtender::TAG);

    $page = Page::factory()->create(['visible_from' => PagePublishSentinel::draftValue()]);
    $component = panelFor($page)->instance();
    $view = $component->viewData;
    $readiness = $component->readiness;
    expect($component->extensions)->toContain('Draft extension');

    $page->update(['visible_from' => null, 'visible_until' => null]);
    $component->refreshAfterPageSaved((int) $page->getKey());

    expect($component->viewData)->not->toBe($view)
        ->and($component->viewData->isLive())->toBeTrue()
        ->and($component->readiness)->not->toBe($readiness)
        ->and($component->readiness->currentState->value)->toBe('published')
        ->and($component->extensions)->toContain('Live extension')->not->toContain('Draft extension');
});

it('ignores a save event belonging to another page', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => PagePublishSentinel::draftValue()]);
    $component = panelFor($page)->instance();
    $view = $component->viewData;
    $readiness = $component->readiness;
    $page->update(['visible_from' => null]);

    $component->refreshAfterPageSaved((int) $page->getKey() + 1);

    expect($component->viewData)->toBe($view)
        ->and($component->readiness)->toBe($readiness);
});

it('leaves out the Live since row when no publication date was recorded', function (bool $expired): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create([
        'visible_from' => null,
        'visible_until' => $expired ? now()->subDay() : null,
    ]);
    $panel = panelFor($page)
        ->assertDontSee(__('capell-admin::publish_panel.published_label'))
        ->assertDontSee(__('capell-admin::publish_panel.published_on'))
        ->assertDontSee('Date not recorded')
        ->assertDontSee('Not published yet');

    expect($panel->instance()->viewData->publishedAt)->toBeNull()
        ->and($panel->instance()->viewData->isExpired())->toBe($expired)
        ->and($panel->instance()->viewData->isLive())->toBe(! $expired);
})->with([false, true]);

it('refreshes cached readiness when the panel itself publishes', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => PagePublishSentinel::draftValue()]);
    $component = panelFor($page)->instance();
    $before = $component->readiness;
    expect($before->currentState->value)->toBe('draft');

    $component->publishNowAction()->call();

    expect($page->refresh()->publishVisibilityState()->value)->toBe('published')
        ->and($component->readiness)->not->toBe($before)
        ->and($component->readiness->currentState->value)->toBe('published');
});

it('does not add a Published row for a page that was never published', function (bool $scheduled): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create([
        'visible_from' => $scheduled ? now()->addDay() : PagePublishSentinel::draftValue(),
        'visible_until' => null,
    ]);

    panelFor($page)
        ->assertDontSee(__('capell-admin::publish_panel.published_label'))
        ->assertDontSee('Not published yet')
        ->assertDontSee('Date not recorded');
})->with([false, true]);

it('retains the recorded publication date for a dated live page', function (): void {
    test()->actingAsAdmin();
    $publishedAt = now()->subDay()->startOfMinute();
    $page = Page::factory()->create(['visible_from' => $publishedAt, 'visible_until' => null]);

    panelFor($page)
        ->assertSee('Live since')
        ->assertSee($publishedAt->translatedFormat('j M Y, H:i'))
        ->assertDontSee('Date not recorded')
        ->assertDontSee('Not published yet');
});

it('names the date a page went live without calling it the last publication', function (string $locale, bool $expired, string $label): void {
    test()->actingAsAdmin();
    app()->setLocale($locale);
    $page = Page::factory()->create([
        'visible_from' => now()->subDays(4),
        'visible_until' => $expired ? now()->subDay() : null,
    ]);

    $panel = panelFor($page)->assertSee($label)->assertDontSee('Last published');

    // A page that was taken offline is not live since any date.
    if ($expired) {
        $panel->assertDontSee(__('capell-admin::publish_panel.published_label'));
    }
})->with([
    'live, English' => ['en', false, 'Live since'],
    'live, German' => ['de', false, 'Online seit'],
    'unpublished, English' => ['en', true, 'Published on'],
    'unpublished, German' => ['de', true, 'Veröffentlicht am'],
]);

it('does not call a switched-off record live', function (bool $enabled, string $label, string $otherLabel): void {
    $view = new PublishPanelViewData(
        status: PublishPanelStatusEnum::published,
        publishedAt: CarbonImmutable::now()->subDays(4),
        goesLiveAt: null,
        expiresAt: null,
        updatedAt: null,
        createdAt: null,
        editorName: null,
        creatorName: null,
        enabled: $enabled,
    );

    $html = view('capell-admin::livewire.partials.publish-status-rows', ['view' => $view, 'isPage' => false])->render();

    expect($html)->toContain($label)
        ->not->toContain($otherLabel);
})->with([
    'switched on' => [true, 'Live since', 'Published on'],
    'switched off' => [false, 'Published on', 'Live since'],
]);

it('shows the workspace row only when the draft handler finds an active saved draft', function (int $draftCount): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
    PageWorkflowState::query()->updateOrCreate(['page_uuid' => $page->uuid], ['status' => PageWorkflowStatus::Draft]);
    $handler = new class($draftCount)
    {
        public ?int $checkedPageId = null;

        public function __construct(private readonly int $draftCount) {}

        public function hasActiveDraft(Page $page): bool
        {
            $this->checkedPageId = (int) $page->getKey();

            return $this->draftCount > 0;
        }
    };
    app()->instance('capell.workspace.page-draft-handler', $handler);

    $panel = panelFor($page)->assertSee(__('capell-admin::publish_panel.published_label'));
    $panel->assertSeeHtml('capell-publish-status-panel');
    expect(domCount(domXPath($panel->html()), '//*[@data-workspace-draft-status]'))->toBe($draftCount > 0 ? 1 : 0)
        ->and($handler->checkedPageId)->toBe((int) $page->getKey());

    if ($draftCount > 0) {
        $panel->assertSee(__('capell-admin::event-sourcing.workflow_status'))
            ->assertSee(__('capell-admin::publish_panel.editorial_status_helper'));
    }
})->with([0, 1]);

it('hides workspace workflow state when no draft handler is installed', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay()]);
    PageWorkflowState::query()->updateOrCreate(['page_uuid' => $page->uuid], ['status' => PageWorkflowStatus::Draft]);

    panelFor($page)->assertDontSeeHtml('data-workspace-draft-status');
});

it('retains the workflow status translation for installed consumers', function (): void {
    expect(__('capell-admin::event-sourcing.workflow_status'))->toBe('Workspace draft');

    // A published workflow template can still use the original translation lookup.
    expect(Blade::render('{{ __("capell-admin::event-sourcing.workflow_status") }}'))->toBe('Workspace draft');
});

it('uses the compatible workflow label on the workspace row', function (): void {
    resolve(Translator::class)->addLines(['event-sourcing.workflow_status' => 'Compatible workspace label'], 'en', 'capell-admin');
    $html = view('capell-admin::event-sourcing.workflow-panel', [
        'status' => PageWorkflowStatus::Draft,
        'note' => null,
    ])->render();

    expect($html)->toContain('Compatible workspace label');
});

it('shows the persisted workspace draft without an installed draft handler', function (): void {
    test()->actingAsAdmin();
    // MySQL keeps the column when an earlier test added it.
    Schema::hasColumn('pages', 'workspace_id')
        || Schema::table('pages', static fn (Blueprint $table) => $table->unsignedBigInteger('workspace_id')->default(0));
    $page = Page::factory()->create(['visible_from' => now()->subDay()]);
    $page->forceFill(['workspace_id' => 42])->save();
    PageWorkflowState::query()->updateOrCreate(['page_uuid' => $page->uuid], ['status' => PageWorkflowStatus::Draft]);

    expect($page->fresh()->getAttribute('workspace_id'))->toBe(42)
        ->and(app()->bound('capell.workspace.page-draft-handler'))->toBeFalse();
    panelFor($page)
        ->assertSeeHtml('data-workspace-draft-status')
        ->assertSee('Workspace draft')
        ->assertSee(__('capell-admin::publish_panel.editorial_status_helper'));
});

it('lets the handler reject a terminal workspace even for a persisted draft record', function (): void {
    test()->actingAsAdmin();
    // MySQL keeps the column when an earlier test added it.
    Schema::hasColumn('pages', 'workspace_id')
        || Schema::table('pages', static fn (Blueprint $table) => $table->unsignedBigInteger('workspace_id')->default(0));
    $page = Page::factory()->create(['visible_from' => now()->subDay()]);
    $page->forceFill(['workspace_id' => 42])->save();
    PageWorkflowState::query()->updateOrCreate(['page_uuid' => $page->uuid], ['status' => PageWorkflowStatus::Draft]);
    app()->instance('capell.workspace.page-draft-handler', new class
    {
        public function hasActiveDraft(Page $page): bool
        {
            return false;
        }
    });

    panelFor($page)->assertDontSeeHtml('data-workspace-draft-status');
});

it('keeps showing the workspace row for an older handler that only counts retained drafts', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay()]);
    PageWorkflowState::query()->updateOrCreate(['page_uuid' => $page->uuid], ['status' => PageWorkflowStatus::Draft]);
    app()->instance('capell.workspace.page-draft-handler', new class
    {
        public function countDrafts(Page $page): int
        {
            return 1;
        }
    });

    panelFor($page)->assertSeeHtml('data-workspace-draft-status');
});

it('names each publishing blocker and explains the next step', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create();
    $page->translations()->delete();
    $page->pageUrls()->delete();

    panelFor($page)
        ->assertSee(__('capell-admin::publish_panel.blocker_translation_missing'))
        ->assertSee(__('capell-admin::publish_panel.blocker_url_active_missing'))
        ->assertSee(__('capell-admin::publish_panel.blocker_next_url_active_missing'));
});

it('says nothing about publishing checks when they pass', function (bool $scheduled): void {
    test()->actingAsAdmin();
    $site = Site::factory()->hasSiteDomains()->create();
    // A site whose default language has a domain, so the publishing readiness report finds no blocker.
    $site->update(['language_id' => $site->siteDomains->first()->language_id]);

    $page = Page::factory()->site($site)->home()->create([
        'visible_from' => $scheduled ? now()->addDay() : PagePublishSentinel::draftValue(),
        'visible_until' => null,
    ]);
    foreach ($site->siteDomains as $domain) {
        $page->translations()->save(Translation::factory()->make(['language_id' => $domain->language_id]));
    }

    $panel = panelFor($page);
    expect($panel->instance()->readiness->blockingCheckIds)->toBe([])
        ->and($panel->instance()->readiness->publicEligible)->toBeFalse()
        ->and($panel->instance()->viewData->status)->toBe($scheduled ? PublishPanelStatusEnum::scheduled : PublishPanelStatusEnum::draft);
    $panel->assertDontSeeHtml('data-publish-blockers')
        ->assertDontSeeHtml('data-publish-checks')
        ->assertDontSee('Ready to publish')
        ->assertDontSee('Not checked yet')
        ->assertDontSee('Page type chosen');
})->with([false, true]);

it('leaves it to the badge to say that a page past its end date is not live, and lists nothing to fix before publishing it again', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->hasSiteDomains()->create();
    $site->update(['language_id' => $site->siteDomains->first()->language_id]);

    $page = Page::factory()->site($site)->home()->create(['visible_from' => now()->subWeek(), 'visible_until' => now()->subDay()]);
    foreach ($site->siteDomains as $domain) {
        $page->translations()->save(Translation::factory()->make(['language_id' => $domain->language_id]));
    }

    panelFor($page)
        ->assertDontSee('Not on your site.')
        ->assertDontSee('Not live yet')
        ->assertDontSee('Publish now.')
        ->assertDontSeeHtml('data-publish-blockers')
        ->assertActionVisible('publishNow');
});

it('links to the page History drawer from the panel', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    panelFor($page)
        ->assertSee(__('capell-admin::event-sourcing.version_history'))
        ->assertSeeHtml('data-version-history-link')
        ->assertSeeHtml('data-capell-content-lock-exempt')
        ->assertSeeHtml("\$wire.dispatch('open-version-history')");
});

it('shows the History link is working until the drawer opens, and refuses a second click meanwhile', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    panelFor($page)
        ->assertSeeHtml('data-version-history-opening')
        ->assertSee(__('capell-admin::event-sourcing.version_history_opening'))
        ->assertSeeHtml('x-on:x-modal-opened.document="opening = false; clearTimeout(timer)"')
        ->assertSeeHtml('x-bind:disabled="opening"')
        ->assertSeeHtml('if (opening) return; opening = true;');
});

it('leaves the day a page comes down to the line above the form, and still lets it be changed', function (bool $scheduledPublish): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create([
        'visible_from' => $scheduledPublish ? now()->addDay() : now()->subDay(),
        'visible_until' => null,
    ]);

    panelFor($page)
        ->assertDontSee(__('capell-admin::publish_panel.expires'))
        ->assertDontSee('Never')
        ->assertActionHidden('setExpiry')
        ->assertActionVisible('scheduleUnpublish');

    $unpublishAt = now()->addDays(3)->startOfMinute();
    $page->update(['visible_until' => $unpublishAt]);

    expect(ResolvePageSavingAction::run($page->refresh(), auth()->user())->line?->text)->toContain('Comes down ');

    panelFor($page)
        ->assertDontSee(__('capell-admin::publish_panel.expires'))
        ->assertActionVisible('setExpiry')
        ->assertActionHidden('scheduleUnpublish');
})->with(['live' => false, 'scheduled' => true]);

it('schedules an unpublish date from the footer menu when none is set', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $when = now()->addDays(2)->startOfMinute();

    panelFor($page)->callAction('scheduleUnpublish', ['unpublish_at' => $when->toDateTimeString()]);

    expect($page->refresh()->visible_until?->equalTo($when))->toBeTrue();
});
