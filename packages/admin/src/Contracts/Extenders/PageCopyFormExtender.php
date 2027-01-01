<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Extenders;

use Capell\Core\Models\Page;
use Filament\Schemas\Components\Component;

/**
 * Adds choices to the window that copies a page, and acts on them once the copy exists.
 * Tag implementations with TAG.
 *
 * The fields stand at the top of the window. Name each after your package so it never
 * shares a key with the page's own fields or another extender's.
 */
interface PageCopyFormExtender
{
    public const string TAG = 'capell-admin:page-copy-form';

    /** @return array<int, Component> */
    public function fields(Page $original): array;

    /**
     * Runs in the same database transaction that created the copy, so an exception
     * here leaves nothing behind.
     *
     * @param  array<string, mixed>  $data  the submitted copy window
     */
    public function copied(Page $original, Page $copy, array $data): void;
}
