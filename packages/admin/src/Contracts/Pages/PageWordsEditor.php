<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Pages;

use Capell\Core\Models\Page;

/**
 * A page editor that can hold a page's words itself, such as one that builds the page from parts.
 * A page whose words it holds opens in it first; every other page opens in the page form, and the
 * form of such a page says where the words are. Register it under PageEditorProvider::TAG.
 *
 * holdsWordsOf() is asked for every row of a list of pages. The page's blueprint, layout and
 * translations are loaded by then: answer from those, or from something read once for the request.
 */
interface PageWordsEditor extends PageEditorProvider
{
    /** Whether the page's words are in this editor, and not in the text boxes of the page form. */
    public function holdsWordsOf(Page $page): bool;

    /** One line for the page form that says where the words are. */
    public function wordsNotice(): string;

    /** The name of the button beside that line, which opens this editor. Empty: no button, for an editor that stands in the page form. */
    public function buttonLabel(): string;
}
