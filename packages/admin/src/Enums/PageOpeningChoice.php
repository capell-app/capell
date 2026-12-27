<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/** Where somebody wants a click on any page to take them. Without a choice, the page decides: see ResolvePageEditorProviderAction. */
enum PageOpeningChoice: string
{
    /** A package's own editor, such as a visual one, for every page it is offered for. */
    case Editor = 'editor';

    case Form = 'form';
}
