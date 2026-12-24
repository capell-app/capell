<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Capell\Core\Models\PageDraft;
use RuntimeException;

/** The draft is not the one this person opened. Nothing was written over it. */
final class PageDraftSavedMeanwhileException extends RuntimeException
{
    /** @param  PageDraft|null  $draft  the draft as it is now, or null when it was published or thrown away */
    public function __construct(public readonly ?PageDraft $draft)
    {
        parent::__construct('The draft of this page was saved, published or thrown away after it was opened.');
    }
}
