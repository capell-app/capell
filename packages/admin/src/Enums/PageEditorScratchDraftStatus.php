<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

enum PageEditorScratchDraftStatus: string
{
    case Conflict = 'conflict';
    case Discarded = 'discarded';
    case Locked = 'locked';
    case Saved = 'saved';
    case TooLarge = 'too_large';
    case Unauthenticated = 'unauthenticated';
    case Unauthorized = 'unauthorized';
}
