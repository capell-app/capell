<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Pages;

use Capell\Core\Models\Page;

/**
 * A package's own editor for a page, such as a visual layout editor. Where first run sends someone
 * to edit their homepage, the first tagged provider that offers an editor for it is used; with none,
 * the page's form editor is.
 */
interface PageEditorProvider
{
    public const string TAG = 'capell-admin:page-editor-provider';

    /** The editor's URL for this page, or null when it is not offered for this page or the signed-in person. */
    public function urlFor(Page $page): ?string;

    /** Whether a person has already saved something for this page in this editor. */
    public function editedByPerson(Page $page): bool;
}
