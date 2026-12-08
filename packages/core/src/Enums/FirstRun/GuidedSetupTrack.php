<?php

declare(strict_types=1);

namespace Capell\Core\Enums\FirstRun;

/**
 * The path a person takes through guided setup: a business owner answers questions about their
 * business and gets a set of pages; a developer building the site in code gets one sample page
 * and the paths and commands they need.
 */
enum GuidedSetupTrack: string
{
    case Business = 'business';
    case Developer = 'developer';

    public static function fromStored(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom($value) : null;
    }
}
