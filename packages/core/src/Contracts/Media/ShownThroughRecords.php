<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Media;

use Illuminate\Database\Eloquent\Model;

/**
 * A record visitors only meet as part of another one, such as an item placed on a page or a section several
 * pages share. It names the records it is placed on, so a picture it holds follows the review of those.
 * A record placed nowhere names none, and visitors do not see it.
 */
interface ShownThroughRecords
{
    /** @return iterable<Model> read without global scopes, so a page being edited in a workspace is found too */
    public function recordsShowingIt(): iterable;
}
