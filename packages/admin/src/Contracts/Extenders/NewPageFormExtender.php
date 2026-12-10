<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Extenders;

use Capell\Core\Models\Page;
use Filament\Schemas\Components\Component;

/**
 * Adds optional choices to the New page form, under the title and page type, and acts
 * on them once the page exists. Layout Builder offers ready-made layouts this way and
 * Navigation offers "Show in menu". Tag implementations with TAG.
 *
 * Fields read the chosen site with `$get('site_id')`. Name each field after your package
 * so two extenders never share a key.
 */
interface NewPageFormExtender
{
    public const string TAG = 'capell-admin:new-page-form';

    /** @return array<int, Component> */
    public function fields(): array;

    /**
     * Runs in the same database transaction that created the page, so an exception
     * here leaves no page behind.
     *
     * @param  array<string, mixed>  $data  the submitted New page form
     */
    public function created(Page $page, array $data): void;
}
