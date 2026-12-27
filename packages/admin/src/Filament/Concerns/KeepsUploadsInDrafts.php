<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Components\Forms\SpatieMediaLibraryFileUpload;
use Capell\Admin\Support\Filament\RestoredUploads;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftUploads;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Keeps a copy of each file added to one of the form's upload boxes with the draft, and
 * gives it back as an upload when the draft is reopened, so its box shows it, checks it
 * and stores it as it would have done the first time.
 */
trait KeepsUploadsInDrafts
{
    /** Stored with a draft that has such files: where its copy of each is, and the file's own name. */
    private const string DRAFT_UPLOADS_KEY = '_capell_draft_uploads';

    /** @var array<string, array{path: string, name: string}> The draft's copy of each file, by the name of its upload. */
    #[Locked]
    public array $draftUploads = [];

    /** Set while a draft is reopened whose list of files the database holds, so a colleague may have added them. */
    private bool $bringsBackFilesOfEverybody = false;

    /**
     * The form as a draft can hold it: each upload is named, and its copy listed.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withKeptUploads(array $data): array
    {
        $used = [];

        array_walk_recursive($data, function (mixed &$value) use (&$used): void {
            if (! $value instanceof TemporaryUploadedFile) {
                return;
            }

            $upload = $value->getFilename();
            $value = [];

            if ($this->keepUpload($upload)) {
                $used[$upload] = $this->draftUploads[$upload];
                $value = $upload;
            }
        });

        return $used === [] ? $data : [...$data, self::DRAFT_UPLOADS_KEY => $used];
    }

    /**
     * A draft's form with its files back in their boxes. A file that has gone is named to
     * the person, and its box shows what the form held before; nothing else is left out.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $before
     * @param  bool  $isShared  the list comes from the page's draft in the database, so a colleague may have added them
     * @return array<string, mixed>
     */
    protected function withUploadsBack(array $payload, ?array $before = null, bool $isShared = false): array
    {
        $kept = $payload[self::DRAFT_UPLOADS_KEY] ?? null;
        unset($payload[self::DRAFT_UPLOADS_KEY]);

        $known = $this->draftUploads;

        foreach (is_array($kept) ? $kept : [] as $upload => $copy) {
            if (is_string($upload) && is_array($copy) && is_string($copy['path'] ?? null) && is_string($copy['name'] ?? null)) {
                $known[$upload] = ['path' => $copy['path'], 'name' => $copy['name']];
            }
        }

        $lost = [];
        $this->bringsBackFilesOfEverybody = $isShared;

        try {
            $state = $this->bringUploadsBack($payload, $before, $known, $lost, isRecovered: true) ?? [];
        } finally {
            $this->bringsBackFilesOfEverybody = false;
        }

        $this->notifyLostUploads($lost);

        return $state;
    }

    /**
     * Whether every file in the open form is still there, brought back from the draft's copy where
     * needed. One that has gone for good is named, so that saving never leaves it out without a word,
     * and its box shows the files of the record again.
     *
     * @param  bool  $isRecovered  whether the browser just put back a form of an earlier visit
     */
    protected function hasEveryUpload(bool $isRecovered = false): bool
    {
        if (! is_array($this->data)) {
            return true;
        }

        $lost = [];
        $this->data = $this->bringUploadsBack($this->data, null, $this->draftUploads, $lost, $isRecovered) ?? [];

        if ($lost === []) {
            return true;
        }

        foreach (RestoredUploads::uploadsIn($this->getSchema('form')) as $upload) {
            if ($upload->getRawState() === null) {
                $upload->loadStateFromRelationships();
                $upload->rawState($upload->getRawState() ?? $this->fileOnRecord($upload));
            }
        }

        $this->notifyLostUploads($lost);

        return false;
    }

    /**
     * A stored file that a draft names may have been replaced or deleted since, and saving would be refused
     * because of it. The same goes for a name the page never had: refused once, it must not come back with the draft.
     * A box left with none shows the files the page has now.
     */
    protected function leaveOutDeletedFiles(): void
    {
        foreach (RestoredUploads::uploadsIn($this->getSchema('form')) as $upload) {
            if (! $upload instanceof SpatieMediaLibraryFileUpload) {
                continue;
            }

            $files = $upload->getRawState();

            if (! is_array($files)) {
                continue;
            }

            $stored = $upload->storedFiles();
            $left = array_filter($files, static fn (mixed $file): bool => ! is_string($file) || TemporaryUploadedFile::canUnserialize($file) || in_array(strtolower((string) $file), $stored, true));

            if (count($left) === count($files)) {
                continue;
            }

            $upload->rawState($left);

            if ($left === []) {
                $upload->loadStateFromRelationships();
            }
        }
    }

    /**
     * The photos the open form has from the page and the form of a draft would not have, by name.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    protected function filesLeftOutOf(array $payload): array
    {
        $uploads = is_array($payload[self::DRAFT_UPLOADS_KEY] ?? null) ? $payload[self::DRAFT_UPLOADS_KEY] : [];
        $names = [];

        foreach (RestoredUploads::uploadsIn($this->getSchema('form')) as $upload) {
            if (! $upload instanceof SpatieMediaLibraryFileUpload) {
                continue;
            }

            $path = explode('.', Str::after((string) $upload->getStatePath(), 'data.'));
            $stored = $upload->storedFileNames();
            $kept = RestoredUploads::recoveredState($path, $this->data, $payload);

            if (! is_array($kept)) {
                // A box the draft does not know keeps its photos. A whole block it does not have goes, with its photos.
                $isInBlock = $path[0] === 'translations' && count($path) > 4;
                $hasLanguage = RestoredUploads::recoveredState(array_slice($path, 0, 3), $this->data, $payload) !== null;

                if ($isInBlock && $hasLanguage && RestoredUploads::recoveredState(array_slice($path, 0, 4), $this->data, $payload) === null) {
                    $names = [...$names, ...array_values($stored)];
                }

                continue;
            }

            $kept = array_filter($kept, is_string(...));
            $left = array_filter($kept, static fn (string $file): bool => isset($stored[strtolower((string) $file)]) || isset($uploads[$file]));

            // With all of its own photos deleted since, the box shows the page's again: see leaveOutDeletedFiles().
            if ($kept === [] || $left !== []) {
                $names = [...$names, ...array_values(array_diff_key($stored, array_flip(array_map(strtolower(...), $left))))];
            }
        }

        return $names;
    }

    /** @return array<string, string> the file that a box without rows of its own has in the record's own fields */
    private function fileOnRecord(BaseFileUpload $upload): array
    {
        $field = Str::after((string) $upload->getStatePath(), 'data.');
        $record = $this->getSchema('form')?->getRecord();
        $path = $record instanceof Model ? data_get($record->attributesToArray(), $field) : null;

        return is_string($path) && $path !== '' ? [(string) Str::uuid() => $path] : [];
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @param  mixed  $before  what the form held at the same place
     * @param  array<string, array{path: string, name: string}>  $known
     * @param  list<string>  $lost
     * @param  bool  $isRecovered  an earlier visit's upload may be about to go, so its copy is used at once
     * @return array<array-key, mixed>|null null for a box that lost its only file, when what it held before is not known
     */
    private function bringUploadsBack(array $state, mixed $before, array $known, array &$lost, bool $isRecovered): ?array
    {
        $lostHere = false;
        // An earlier version stored an upload as an empty list, and lost the file.
        $isUploadBox = ! array_any($state, static fn (mixed $value): bool => is_array($value) && $value !== []);

        foreach ($state as $key => $value) {
            // Livewire leaves an upload in a block it has not seen before as the signed text the browser sent.
            if (is_string($value) && Str::isUuid($key) && TemporaryUploadedFile::canUnserialize($value)) {
                $value = TemporaryUploadedFile::unserializeFromLivewireRequest($value) ?? [];
                $state[$key] = $value;
            }

            if (is_array($value) && $value !== []) {
                $state[$key] = $this->bringUploadsBack($value, is_array($before) ? ($before[$key] ?? null) : null, $known, $lost, $isRecovered);

                if ($state[$key] === null) {
                    unset($state[$key]);
                }

                continue;
            }

            $upload = match (true) {
                $value instanceof TemporaryUploadedFile => $value->getFilename(),
                is_string($value) && isset($known[$value]) => $value,
                default => null,
            };

            if ($upload === null && ! ($value === [] && $isUploadBox && Str::isUuid($key))) {
                continue;
            }

            $copy = $known[$upload ?? ''] ?? null;

            if ($value instanceof TemporaryUploadedFile
                && ($copy === null || ! $isRecovered)
                && rescue(static fn (): bool => $value->exists(), false)) {
                continue;
            }

            $file = $upload === null || $copy === null ? null : $this->bringUploadBack($upload, $copy);

            if ($file instanceof TemporaryUploadedFile) {
                $state[$key] = $file;

                continue;
            }

            $lostHere = true;
            $lost[] = $copy['name'] ?? (string) __('capell-admin::scratch_drafts.upload_without_name');
            unset($state[$key]);
        }

        // An empty box deletes the photo on the page with the next save, so it is only left empty when a person emptied it.
        return $lostHere && $state === [] ? (is_array($before) ? $before : null) : $state;
    }

    /** @param  array{path: string, name: string}  $copy */
    private function bringUploadBack(string $upload, array $copy): ?TemporaryUploadedFile
    {
        $file = rescue(fn (): ?TemporaryUploadedFile => resolve(EditorDraftUploads::class)->bringBack($copy['path'], $copy['name'], auth()->user(), $this->bringsBackFilesOfEverybody));

        if ($file instanceof TemporaryUploadedFile) {
            $user = auth()->user();

            // A colleague's file is copied, so it is still there when only this person's own words name it.
            if ($this->bringsBackFilesOfEverybody && $user instanceof Authenticatable && ! str_starts_with($copy['path'], EditorDraftUploads::DIRECTORY . '/' . $user->getAuthIdentifier() . '/')) {
                $own = rescue(static fn (): ?string => resolve(EditorDraftUploads::class)->keep($file, $user));
                $copy['path'] = is_string($own) ? $own : $copy['path'];
            }

            // Known by its new name, so the draft makes no second copy, and by the old one, which the
            // browser's own recovery still uses.
            $this->draftUploads[$file->getFilename()] = $copy;
            $this->draftUploads[$upload] = $copy;
        }

        return $file;
    }

    /** One copy for each upload, however often the draft is saved. */
    private function keepUpload(string $upload): bool
    {
        $user = auth()->user();

        if (isset($this->draftUploads[$upload]) || ! $user instanceof Authenticatable) {
            return isset($this->draftUploads[$upload]);
        }

        $file = TemporaryUploadedFile::createFromLivewire($upload);
        // The words still have to be saved when the file cannot be.
        $path = rescue(static fn (): ?string => resolve(EditorDraftUploads::class)->keep($file, $user));

        if (! is_string($path)) {
            return false;
        }

        $this->draftUploads[$upload] = ['path' => $path, 'name' => mb_scrub($file->getClientOriginalName())];

        return true;
    }

    /** @param  list<string>  $lost */
    private function notifyLostUploads(array $lost): void
    {
        if ($lost === []) {
            return;
        }

        Notification::make('draft-uploads-lost')
            ->warning()
            ->title(trans_choice('capell-admin::scratch_drafts.uploads_lost', count($lost), ['files' => implode(', ', $lost)]))
            ->persistent()
            ->send();
    }

    /** Copies of uploads that this person's kept words name. */
    private function knowDraftUploads(mixed $uploads): void
    {
        foreach (is_array($uploads) ? $uploads : [] as $upload => $copy) {
            if (is_string($upload) && is_array($copy) && is_string($copy['path'] ?? null) && is_string($copy['name'] ?? null)) {
                $this->draftUploads[$upload] ??= ['path' => $copy['path'], 'name' => $copy['name']];
            }
        }
    }
}
