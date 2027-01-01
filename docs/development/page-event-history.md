# Page Event History and Rollback

Capell Core records page revisions as stored events while pages remain ordinary Eloquent models. The event stream provides history and recovery; it is not the primary write model for page editing.

## What Core Records Automatically

`RecordPageRevision` listens for `PageSaved`. After each page save it captures the page through `PageStateSerializer` and appends `PageRevisionRecorded` to the page aggregate.

The captured state includes the page and its owned content relationships. `PageProjector` maintains the queryable `page_revisions` index from those events. Revision replay does not restore historical page fields or translations. The same projector also handles explicit workflow events and can update `visible_from` or `visible_until` while replaying them, so replay still needs an operational window.

A copy of a page staged in a workspace has the page's `uuid`, so both are in one stream of versions. The `workspace_id` in an event's metadata says whose version it is: the workspace of the copy, or 0 for the page itself. Review steps have it too. The words and addresses of a copy can only be read inside its workspace, so Core captures and restores a copy through `PageReviewGuard::runInRecordContext()`. A package that stages copies puts `runInRecordContext(Model $record, callable $callback)` on the handler it binds, and enters the workspace of the record there.

The History drawer of a page lists the page's own versions. On a copy it lists the copy's versions and those of the page, never those of another copy. `CompareWithPreviousVersionAction` compares a version with the one before it of the same copy, and the first version of a copy with the page.

`Page` is the only model registered by Core:

```php
$eventSourcedRegistry->register(
    Page::class,
    PageAggregate::class,
    PageStateSerializer::class,
);
```

Do not describe every Capell model as event sourced. Packages can register another model only when they own an aggregate, a deterministic state serializer, and the operational consequences of replay and rollback.

## Workflow Event Boundary

`PageAggregate` defines events and transition rules for review, approval, change requests, scheduling, publication, unpublishing, and archiving. Core registers the corresponding projector and reactor so packages can use that infrastructure.

The base page editing path does not call those workflow transitions automatically. In an unextended install, the production bridge records `PageRevisionRecorded` after `PageSaved`. A package that uses a workflow transition must invoke the aggregate explicitly and test the resulting read model and side effects.

Publishing Studio owns the full editorial workflow: isolated drafts, comparison, assignments, field comments, approvals, scheduling, release checks, and editorial recovery UI. It builds on Core history and rollback rather than moving those engine contracts into the package.

![Conceptual page history from v1 through v2 and v3, then a validated restore of v1 appended as a new v4 history event](../images/capell-page-history-rollback.svg)

_Rollback restores the selected state after comparison and validation, then appends a new history event; it does not erase later history._

[Canonical Mermaid source](../images/capell-page-history-rollback.mmd)

## Publication Transition Integration

UI and package code should call
`Capell\Core\Actions\Publishing\TransitionPublicationAction` with a
`PublicationTransitionRequestData`. Core first asks the container-bound
`Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition` whether the actor can
update the publishable record. The default
`GatePublicationTransitionAuthorizer` checks the record's `update` policy; an application
may replace that binding when it needs a different authorisation boundary.

For a permitted transition that changes visibility, Core emits:

1. `PublicationTransitioning` after evaluation and before persistence.
2. `PublicationTransitioned` after `visible_from` and `visible_until` are saved
   successfully.

Both events expose the same `transitionId`,
`PublicationTransitionRequestData`, and evaluated `PublicationTransitionResultData`, so
listeners can correlate before/after work without reconstructing the transition. They
are notifications rather than veto hooks: listener exceptions are reported and do not
cancel persistence or change the returned result. Put authorisation in
`AuthorizesPublicationTransition`, and keep event listeners safe to retry when they
dispatch queued follow-up work.

No transition event is emitted for an unauthorized, unchanged, invalid, or failed
transition. If persistence fails after `PublicationTransitioning`, there is no matching
`PublicationTransitioned`; integrations that record both should use `transitionId` to
identify an incomplete attempt.

## Page URL Changes

`Capell\Core\Events\PageUrlChanged` is emitted after an existing `PageUrl` changes its
`url` or `target_url`. It carries the Page URL, site, and language IDs, the previous URL,
and the new URL. `page_id` is populated only when the URL belongs to Core's `Page` model;
it is `null` for other pageable models.

Use this event for redirect history, search-index updates, or other work that reacts to
a completed URL change. It is not emitted for a newly created URL or for saves that leave
both URL fields unchanged.

## Previewing and Applying Rollback

### Choose the recovery scope

| Mechanism | What it restores | Persistence boundary |
| --- | --- | --- |
| Editor undo/redo | Recent editor state, such as Layout Builder's container and widget snapshots. | Layout Builder applies a snapshot to its current editor state and marks it modified; this is not a page-event rollback. Save through the editor to persist the result. |
| Private scratch recovery | An author's unsaved form payload, scoped by user, site, record, locale and editor context. | Scratch data is stored separately and cleared after 90 days without a return. Admin restores it into the page form; restoring scratch does not save the page or append a rollback event. |
| Persisted page rollback | A selected historical page state and its owned relationships. | Core compares and validates the target, validates again on apply, then restores it and appends `PageRolledBack`. Later history remains available. |

For example, undo a recent widget move in the editor; recover an interrupted page edit from private scratch; use persisted rollback when already-saved page content must return to an earlier version. These mechanisms have different scopes and are not interchangeable history stores.

Source: [Layout Builder editor undo/redo](https://github.com/capell-app/layout-builder/blob/main/src/Livewire/Filament/LayoutBuilder.php), [scratch storage](../../packages/core/src/Actions/EditorScratchDrafts/SaveEditorScratchDraftAction.php), [Admin scratch restoration](../../packages/admin/src/Filament/Resources/Pages/Pages/EditPage.php), and [rollback service](../../packages/core/src/EventSourcing/Rollback/RollbackService.php).

Use the Actions instead of calling `RollbackService` from UI code:

```php
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\Models\Page;

function rollbackPage(Page $page, int $targetVersion): void
{
    $preview = BuildRollbackPreviewAction::run($page, $targetVersion);

    if (! $preview->isBlocked()) {
        ApplyRollbackAction::run($page, $targetVersion);
    }
}
```

The preview reconstructs the target state, compares it with current content, and runs every validator registered for the model. Core registers URL uniqueness and page referential-integrity validators.

Apply performs the validation again inside the recovery path, restores the page and owned relationships, and appends `PageRolledBack` with the page as it is afterwards. A record can hold something its last version does not, such as words that a package staged in a copy without a version. Apply first records that as a version, so nothing is lost. `RollbackService::isRecorded()` tells whether the last version holds the record as it is now. Existing events remain unchanged. `activeContentVersion()` reports the restored origin while `currentVersion()` continues to report the newer stream head, which allows a later roll-forward. Both look at the whole stream. Where a page has staged copies, give `activeContentVersion()` the newest version of the record you ask about.

The admin History drawer refuses a restore while another editor holds the page's content lock, the same rule that blocks their Save, so the restore cannot replace work they have not saved yet. The editor holding the lock, or anyone who takes it over, can restore.

Rollback restores content state, not unrelated operational data. For example, page URL visit counts remain live rather than returning to their historical value.

### What a restore leaves as it is

A restore brings back the words, pictures and settings of a version. It keeps what visitors and other people rely on now:

- **The web address**, with the slug, parent page and position that make it. `ApplyRollbackAction` changes it only with `restoreAddress: true`, the box **Also bring back the old address** in the History drawer. The address the page had then redirects to the old one, as after a change by hand.
- **Languages added since the version**, with their words, addresses and property values. `removeAddedLanguages: true`, the box **Also remove the languages added since**, removes them.
- **The publication dates**, when those of the version would take a page offline that visitors can open now. The preview says so.

The preview names what these boxes would do in `oldAddresses` and `addedLanguageIds`. Reverting an entry of the activity log keeps both, but brings back the address when the entry is a move and the dates (`restoreDates: true`) when it is a change of dates. A version that puts a hidden page live says so first.

A version without words does not say that the page had none, and a version of a staged copy does not say where the live page belongs. `RestorableState` takes such things out of the target state, so the page keeps its own, and adds a warning to the preview. The History drawer shows it before the restore.

| The version | What the page keeps |
| --- | --- |
| Is of another copy: a staged copy's version on the live page, or the other way round | Its site, parent page, position, slugs, addresses and publication dates, the languages only it has, and everything the version has nothing of |
| Holds no words | The same, and its words and editing mode |
| Is one of the two above, or from before a publish replaced the page's translations, and there are property values for one language | All its property values |
| Holds words but no addresses | Its addresses |
| Does not say whose it is, where a package can stage copies | Its terms, property values and other sections of which the version has none |

The first two are partial versions: the page would not be as it was then, and the words can be ones that nobody has reviewed. `ApplyRollbackAction` refuses them unless it is called with `acceptPartial: true`, which says that the person has seen the warnings. Code that restores without asking, such as the revert in the activity log, leaves that out.

A version recorded before an event's metadata had a `workspace_id` does not say whose it is. It counts as one of the page itself, so the live page gets everything in it, with its addresses, parent page and dates. Where a package can stage copies (`PageReviewGuard::handler()` returns its handler), it can be one of a copy all the same. The preview then warns about that, and `ApplyRollbackAction` refuses the version without `acceptPartial: true`.

A staged copy can only be restored where its workspace is entered. The preview is blocked when the person may not use the workspace, or when nobody is signed in, as in a queued job or a console command. A copy saved there still gets a version without words.

## Contributing Package-Owned Page State

A page revision captures the page's attributes, translations, URLs, property values and taxonomy terms. State an optional package owns for a page, such as a page layout, joins the revision through a tagged `PageStateContributor`:

```php
use Capell\Core\EventSourcing\Contracts\PageStateContributor;

$this->app->tag([PackagePageStateContributor::class], PageStateContributor::TAG);
```

The contributor names its snapshot section with `key()`, captures its rows from the database in `capture()`, and replaces them in `restore()`. Restore runs inside the rollback transaction with model events silenced, so it must not rely on observers. The section may be of another copy of the page, so give the rows the key and the workspace of the page passed to `restore()`, not those in the section. Each section appears as its own entry in the rollback preview, and validators registered for `Page` receive it in the target state. A key that repeats a core section or another contributor is refused.

Revisions recorded before a contributor was installed have no section for it. Rolling back to one leaves that contributor's current state as it is, and the preview does not list it as removed. A contributor that changes the shape of its section must keep restoring every shape it has written.

### Limiting what a version puts back

Some package state cannot always go back, for example because another page now shows it too. Let the contributor implement `LimitsRestoredState` as well. `restorable()` receives the recorded section and returns a `RestorableSectionData`: the section as it would be put back, with today's content in place of what has to stay, and a sentence for each part that stays. The preview compares with that section and shows the sentences as warnings. `restore()` must make the same decision again, because the page can have changed since the preview.

### Recording a change that does not save the page

Only a save of the page records a version. A package that changes its own state runs the change through `RecordPageChangeAction`:

```php
use Capell\Core\EventSourcing\Actions\RecordPageChangeAction;
use Capell\Core\EventSourcing\Support\PageChangeNote;

RecordPageChangeAction::run(
    $page,
    fn () => $this->saveBlocks($blocks),
    fn (array $before, array $after): PageChangeNote => new PageChangeNote(__('package::history.block_changed')),
);
```

One change makes one version, also when it saves the page along the way, and a change that leaves everything as it was adds none. When no version holds what was there before, that is recorded first, so the first change can be undone too. A note with `isRestorable: false` keeps the version readable in History without a restore: the button is not shown and `ApplyRollbackAction` refuses it.

### Keeping the files a version needs

A picture that was replaced waits in the trash until `capell:purge-soft-deleted-media` deletes its file. If your section names pictures, tag a `KeepsMediaInTrash` and answer `true` from `needsInTrash()` while a stored version names the file. Otherwise the restored version has an empty frame.

### Writing a package's changes in words

By default, History lists the section of a package under its key. Tag a `ReadsPackageChanges` to say in words what changed, such as "Customer reviews added". `section()` names the contributor's key, and `changes()` receives the section before and after. Either is `null` when that version was recorded before the package kept the section.

### Naming the fields of a package

History shows each changed field under its label in the form. Core knows its own labels. A field without a name is read from its key, so `hero_text` becomes "Hero text", and a setting that only appeared goes under **Technical details**. To give your fields their own labels, tag a `NamesChangedFields`:

```php
use Capell\Admin\Contracts\Activity\NamesChangedFields;
use Capell\Core\Models\Page;

final class PackageFieldNames implements NamesChangedFields
{
    public function changedFieldNames(string $modelClass): array
    {
        return $modelClass === Page::class
            ? ['translations.meta.hero' => __('package::form.hero_text'), 'meta.show_hero' => __('package::form.show_hero')]
            : [];
    }
}

$this->app->tag([PackageFieldNames::class], NamesChangedFields::TAG);
```

A path that starts with `translations.` is a field each language has, and is shown with the words of the page. Any other path is a setting. The same names are used for the activity of sites, layouts and other records.

## Adding a Rollback Validator

Packages should validate relationships they own without changing `RollbackService`:

```php
use Capell\Core\EventSourcing\Rollback\RollbackValidatorRegistry;
use Capell\Core\Models\Page;

resolve(RollbackValidatorRegistry::class)->register(
    Page::class,
    PackagePageRollbackValidator::class,
);
```

The validator implements `RollbackValidator` and returns `RollbackIssueData` records. A blocking issue prevents apply; a warning remains visible in the preview.

Keep validators deterministic and read-only. They inspect the proposed historical state against current database reality; they must not repair data as a side effect.

## Replay and Operations

Capell registers projectors and reactors explicitly and disables application-path auto-discovery. Stored events are ordered by `aggregate_version` for aggregate replay and rollback reads. `PageAggregate` passes over the events that hold a whole record when it is loaded, so a save does not get slower with every version a page has. An aggregate of your own does the same for the events it names in `versionEvents()`. Name an event there only while the aggregate has no method that takes it: that method would run when the event is recorded and not when the aggregate is loaded again.

Before replaying projections in an application:

1. Back up the database, including `stored_events`.
2. Stop concurrent content operations that depend on the affected projection.
3. Confirm the replay targets `PageProjector`; do not treat replay as content restoration, and account for workflow events updating page visibility columns.
4. Rebuild the projection with `php artisan event-sourcing:replay 'Capell\Core\EventSourcing\Projectors\PageProjector'`.
5. Compare page revision and workflow read-model counts, then run the page event-sourcing integration tests.

Use rollback Actions when the goal is to restore page content. Use projector replay to rebuild projections from an intact event stream, with the understanding that projected workflow events also synchronise page visibility.

## Tests

Run the focused Core coverage:

```bash
vendor/bin/pest packages/core/tests/Integration/EventSourcing packages/core/tests/Unit/EventSourcing --configuration=phpunit.xml
```

The integration tests cover automatic revision recording, serializer round trips, rollback preview/apply, URL conflicts, preservation of live analytics, and active-content version behaviour. Aggregate invariant tests cover the workflow transitions exposed for integrations.
