<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/** Kept with PageOpeningPreference, for released versions of extensions that name it. */
enum PageOpeningChoice: string
{
    /** A package's own editor, such as a visual one, for every page it is offered for. */
    case Editor = 'editor';

    case Form = 'form';
}
