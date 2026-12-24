<?php

declare(strict_types=1);

namespace Capell\Core\Support\EditorScratchDrafts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Images added to the text of an editor scratch draft. An upload's own preview
 * address expires within the hour, so the draft keeps a copy under the name of
 * the person who added it. Saving the record stores the image for good; the copy
 * goes with the draft.
 */
final class EditorDraftImages
{
    use PrunesUnusedDraftFiles;

    public const string DIRECTORY = 'editor-draft-images';

    public function store(UploadedFile $image, Authenticatable $user): ?string
    {
        $path = $image->store($this->directory($user), ['disk' => $this->diskName(), 'mimetype' => $image->getMimeType()]);

        if (! is_string($path)) {
            return null;
        }

        // Some disks set visibility on the bucket and refuse it per file.
        rescue(fn () => $this->disk()->setVisibility($path, 'public'), report: false);

        return $path;
    }

    public function isDraftImage(string $path): bool
    {
        return str_starts_with($path, self::DIRECTORY . '/');
    }

    /**
     * Whether this person added the image and its file is still there. Paths come
     * back from the browser, so nothing outside their own folder is ever read.
     */
    public function has(string $path, ?Authenticatable $user): bool
    {
        return $user instanceof Authenticatable
            && preg_match('#^' . preg_quote($this->directory($user), '#') . '/[A-Za-z0-9]+\.[A-Za-z0-9]+$#D', $path) === 1
            && $this->disk()->exists($path);
    }

    /** Whether it is the file of a draft's image, whoever added it. Never for a path that comes from the browser. */
    public function exists(string $path): bool
    {
        return preg_match('#^' . preg_quote(self::DIRECTORY, '#') . '/[A-Za-z0-9-]+/[A-Za-z0-9]+\.[A-Za-z0-9]+$#D', $path) === 1
            && $this->disk()->exists($path);
    }

    public function url(string $path): string
    {
        return $this->disk()->url($path);
    }

    /** @return resource|null */
    public function readStream(string $path): mixed
    {
        return $this->disk()->readStream($path);
    }

    private function directory(Authenticatable $user): string
    {
        return self::DIRECTORY . '/' . $user->getAuthIdentifier();
    }

    private function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    /** The disk the admin's text editors keep their published images on, so its addresses work in both. */
    private function diskName(): string
    {
        $disk = config('filament.default_filesystem_disk', config('filesystems.default'));

        return is_string($disk) && $disk !== '' && $disk !== 'local' ? $disk : 'public';
    }
}
