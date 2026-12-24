<?php

declare(strict_types=1);

namespace Capell\Core\Support\EditorScratchDrafts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Files added to an upload box of a form whose draft is kept. Livewire deletes a
 * temporary upload after a day and a draft stays for longer, so the draft keeps a
 * copy, under the name of the person who added it.
 *
 * Nothing has checked these files yet: their field does that when the form is saved.
 * So they stay on the disk Livewire keeps temporary uploads on, under a name without
 * an extension, and only ever come back as a temporary upload.
 */
final class EditorDraftUploads
{
    use PrunesUnusedDraftFiles;

    public const string DIRECTORY = 'editor-draft-uploads';

    /** Copies the upload and returns the copy's path, or null when it could not be copied. */
    public function keep(TemporaryUploadedFile $upload, Authenticatable $user): ?string
    {
        $path = $this->directory($user) . '/' . Str::random(40);

        return $this->disk()->copy(FileUploadConfiguration::path($upload->getFilename(), false), $path) ? $path : null;
    }

    /**
     * A new temporary upload of the copy, under the file's own name, or null when this person has no such copy.
     *
     * @param  bool  $isShared  the path comes from a draft that is shared, as the database holds it, so a colleague may have
     *                          added the file. Never true for a path that comes from the browser.
     */
    public function bringBack(string $path, string $name, ?Authenticatable $user, bool $isShared = false): ?TemporaryUploadedFile
    {
        if (! ($isShared ? $this->exists($path) : $this->has($path, $user))) {
            return null;
        }

        // Livewire reads a file's own name from beside the upload, or on S3 from the upload's name.
        $named = new UploadedFile('', $name, error: UPLOAD_ERR_NO_FILE);
        $isNamedInPath = FileUploadConfiguration::isUsingS3();
        $filename = $isNamedInPath
            ? TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded($named)
            : TemporaryUploadedFile::generateHashName($named);
        $temporaryPath = FileUploadConfiguration::path($filename, false);

        if (! $this->disk()->copy($path, $temporaryPath)) {
            return null;
        }

        if (! $isNamedInPath) {
            $this->disk()->put($temporaryPath . '.json', json_encode(['name' => $name], JSON_THROW_ON_ERROR));
        }

        return TemporaryUploadedFile::createFromLivewire($filename);
    }

    private function exists(string $path): bool
    {
        return preg_match('#^' . preg_quote(self::DIRECTORY, '#') . '/[A-Za-z0-9-]+/[A-Za-z0-9]{40}$#D', $path) === 1 && $this->disk()->exists($path);
    }

    /**
     * Whether this person added the file and its copy is still there. Paths come back
     * from the browser, so nothing outside their own folder is ever read.
     */
    private function has(string $path, ?Authenticatable $user): bool
    {
        return $user instanceof Authenticatable
            && preg_match('#^' . preg_quote($this->directory($user), '#') . '/[A-Za-z0-9]{40}$#D', $path) === 1
            && $this->disk()->exists($path);
    }

    private function directory(Authenticatable $user): string
    {
        return self::DIRECTORY . '/' . $user->getAuthIdentifier();
    }

    private function disk(): Filesystem
    {
        return FileUploadConfiguration::storage();
    }
}
