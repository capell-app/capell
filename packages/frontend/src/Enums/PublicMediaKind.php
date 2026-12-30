<?php

declare(strict_types=1);

namespace Capell\Frontend\Enums;

/** How a media item is shown to a visitor. */
enum PublicMediaKind
{
    case Picture;
    case Film;
    case ProviderFilm;
    case Sound;
    case Document;
}
