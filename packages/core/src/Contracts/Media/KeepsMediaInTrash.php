<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Media;

use Capell\Core\Models\Media;

/**
 * For a package that can bring a file back from the trash later, such as a picture that an earlier version of a page
 * shows. Files in the trash are deleted for good after some time, except those that are still needed.
 *
 * Tag an implementation with {@see self::TAG}.
 */
interface KeepsMediaInTrash
{
    public const string TAG = 'capell.keeps-media-in-trash';

    public function needsInTrash(Media $media): bool;
}
