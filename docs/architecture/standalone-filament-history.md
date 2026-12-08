# Standalone Filament History Plugin: Design

Page history and restore is the first thing Capell shows a developer. It cannot be lifted out of Core for other models: Core's history is event-sourced, `Page` is the only model registered with the event-sourcing registry, and each registered model needs its own aggregate, state serializer and projector (see [Page Event History and Rollback](../development/page-event-history.md)). A plugin that gives any Filament resource a history needs a smaller, generic engine.

This note decides that engine before it is built. The plugin is a separate MIT package (working name `capell-app/filament-history`; the repository name and making it public are the owner's decision) that requires only PHP ^8.4, Laravel ^13 and Filament ^5, and no `capell-app/*` package. It is built after the standalone Record Switcher plugin has proved the same publishing steps.

## Storage

One table, `record_revisions` by default. The name is configurable (`filament-history.table`) because a host may already have a table with that name; the migration refuses to run when the configured table exists and was not created by this package.

| Column | Type | Meaning |
| --- | --- | --- |
| `id` | big integer | Primary key |
| `revisionable_type` | string(191) | The record's morph class (`getMorphClass()`, so a morph map is respected) |
| `revisionable_id` | string(64) | The record's key as a string, so integer, UUID and ULID keys all fit |
| `version` | unsigned integer | 1, 2, 3 … per record, assigned inside the save transaction |
| `event` | string(16) | `created`, `updated` or `restored` |
| `restored_from_id` | big integer, nullable | For a `restored` revision, the revision whose state was written back |
| `state` | JSON (or text when the whole state is encrypted) | The captured state, described below |
| `omitted` | JSON, nullable | Attribute names left out because of the size limit |
| `causer_type`, `causer_id` | nullable morph | The signed-in user at the time of the save; null for console, queue and seeders |
| `created_at` | timestamp | When the revision was recorded. No `updated_at`: a revision is never edited |

Indexes: unique `(revisionable_type, revisionable_id, version)`, and `(causer_type, causer_id)`. There is no foreign key to the record, because the record can live in any table.

Each revision holds the full state, not a diff from the previous one. Restore then reads one row, a revision stays readable after older ones are pruned, and compare is a diff of two rows. The cost is storage, which the limits below bound.

## What is captured

A model opts in with a `HasRevisions` trait. The trait registers an observer that records a revision after `created` and after `updated` when at least one captured attribute changed. A save that changes nothing captured (only `updated_at`, or only excluded attributes) records nothing.

Captured state has two parts:

- **Attributes.** Every attribute in the saved row (`getRawOriginal()` after the save), minus:
  - the primary key, `created_at` and `updated_at`;
  - the model's `$hidden` attributes (password hashes, remember tokens);
  - attributes the model lists in `revisionExcludedAttributes()`;
  - attributes listed globally in `filament-history.excluded_attributes`.
  An attribute listed in `revisionIncludedAttributes()` is captured even when it is in `$hidden`, so a model can keep an encrypted secret in its history on purpose.
- **Relations the model opts in.** `revisionRelations()` returns relation names. Supported in the first version:
  - `BelongsToMany` and `MorphToMany`: the related keys and the captured pivot columns;
  - `HasMany`, `HasOne`, `MorphMany` and `MorphOne`: each child's attributes, captured by the same rules as the parent's.
  One level only: a child's own relations are not followed. `BelongsTo` needs no entry because its foreign key is an attribute.

The observer records a relation change only when the parent model is saved. A Filament relation manager that edits children without saving the parent does not create a revision; the first version says this in the README rather than observing every child model.

## Casts, encrypted attributes and uploads

**Raw values are stored.** State holds what the database holds, not the cast value: JSON columns as their JSON string, dates in the database format, enums as their backing value, custom casts in their stored form. This keeps a round trip exact. Restoring a cast value through the model would re-run the cast on the way back in, which changes date precision, re-orders JSON keys and, for encrypted attributes, encrypts the ciphertext a second time.

**Encrypted attributes stay encrypted.** An attribute cast as `encrypted`, `encrypted:array` or similar is stored as the ciphertext from the row, so the revisions table never holds its plain value. Two consequences are stated in the README:

- a revision written before an `APP_KEY` rotation can only be shown or restored while the old key is in `APP_PREVIOUS_KEYS`;
- the compare screen shows an encrypted attribute as "changed" or "unchanged", never its value, unless `filament-history.reveal_encrypted` is true and the user may update the record.

`filament-history.encrypt_state` (default false) encrypts the whole `state` column with the application's encrypter, for applications whose ordinary columns hold personal data.

**Compare decodes through the model.** To show a value, the plugin loads the raw state into a new, unsaved instance of the model (`newInstance()->setRawAttributes($state)`) and reads each attribute through its cast. Attributes that no longer exist on the table are shown as "no longer a column".

**Uploads are paths, not files.** A Filament `FileUpload` stores a path or list of paths in an attribute, so history captures the path. The plugin never copies, keeps or deletes files. Restoring an old revision writes the old path back; if that file has since been deleted from the disk, the record points at a missing file. The restore preview checks each path the model declares in `revisionFileAttributes()` against its disk and lists missing files as a warning before the user confirms. Spatie Media Library media are not captured in the first version: they are rows in another table plus files, and restoring them properly means restoring files.

## Restore rule

Restore writes the old state as a new save, then appends a new revision. It never deletes or edits later revisions. This is the same rule as Core's page rollback.

In one database transaction:

1. Lock the record (`lockForUpdate`).
2. Take the revision's attributes that still exist as columns and are still captured (an attribute excluded since the revision was written is left as it is now). Attributes added since the revision was written are left as they are.
3. Set them as raw attributes on the record (`setRawAttributes(array_merge(current, restored))`, so casts are not re-applied) and `save()`. The model's normal events fire, so the host's observers (search index, cache, audit) see the change as an ordinary update.
4. For each captured relation: `sync()` the keys and pivot columns for many-to-many relations; for owned children, update children whose keys are in the revision, re-create those that were deleted, and delete those that are not in the revision (soft-deleting when the child model uses `SoftDeletes`).
5. The observer sees the restore flag and records exactly one revision, with `event = restored` and `restored_from_id` set, instead of an ordinary `updated` revision.

If any step fails, such as a unique index rejecting an old slug that another record now uses, the transaction rolls back and the user sees the database's reason in plain words. Nothing is half restored. A model may refuse a restore before anything is written by returning a reason from `revisionRestoreBlocker(Revision $revision): ?string`.

Any revision can be restored, including the one a restore replaced, so a restore is undone by restoring the revision recorded just before it.

Deleted records are out of scope: Filament already restores soft-deleted records, and the plugin keeps a hard-deleted record's revisions until pruned so that an application can read them.

## Limits and pruning

- `filament-history.max_state_bytes` (default 512 KB). When the encoded state is larger, the largest attributes are left out one by one until it fits, and their names go in `omitted`. The save itself is never blocked. Restoring that revision leaves the omitted attributes as they are now, and the compare screen labels them "not kept: too large".
- `filament-history.keep.revisions` (default 100) and `filament-history.keep.days` (default null) per record. `php artisan filament-history:prune` deletes revisions beyond either limit, oldest first, and always keeps each record's newest revision. Revisions whose record no longer exists are deleted after `filament-history.keep.orphan_days` (default 30). The README tells the host to schedule the command daily; the plugin does not schedule it itself.
- Revisions are written inside the same transaction as the save, so a long transaction grows by one insert per save. The plugin does not queue revision writes, because a queued write could record state from a later save.

## Permissions and the Filament screen

- A `HistoryAction` for `EditRecord` pages lists revisions with version, causer and time, opens a field-by-field compare against the current state (only changed fields are shown), and offers restore with a confirmation that lists what will change and any missing files.
- Viewing history needs the `update` ability on the record, because history shows earlier values.
- Restoring needs a `restoreRevision` ability on the record's policy, and is denied when the policy does not define it. Without it the action is hidden and a direct Livewire call returns 403.
- Filament tenancy is respected because history is always read through the record, which Filament has already scoped.

## Out of scope

Drafts, scheduled publishing, review and approval, comments, release checks and editorial workflow stay in Capell and Publishing Studio. The plugin also leaves out: history for models that do not use `HasRevisions`; relation depth beyond one level; Spatie Media Library media; restoring hard-deleted records; and any public or API view of history.

## What Capell's page history does that this plugin does not

The README says plainly that Capell's own page history does more, and names these two things:

1. **Restore is checked against the site before anything is written.** Capell builds a rollback preview that runs every validator registered for the model, including URL uniqueness and page referential integrity, against the current database, blocks the restore on a blocking issue, and runs the validators again when applying. The plugin relies on database constraints and an optional per-model hook, and reports a failure after the transaction rolls back.
2. **A page is captured and restored as a whole, including state other packages own.** A Capell page revision holds the page's attributes, translations, URLs, property values and taxonomy terms, and any package can add its own section (a page layout, for example) through a tagged `PageStateContributor` that captures and restores its rows inside the rollback transaction. The plugin captures a model's own attributes and the direct relations it opts in, one level deep.

## Cost of a second history engine

Capell keeps its event-sourced page history and does not use this plugin for pages. The plugin shares no code with Core, so the two engines can change independently. The cost is a second, small engine to maintain: a trait, an observer, a `Revision` model, a restore action, a prune command and one Filament action, tested on SQLite, MySQL and PostgreSQL. That cost is accepted because it is the only way to offer history to Filament developers who do not run Capell, and extracting Core's engine would pull the event-sourcing stack into every install.
