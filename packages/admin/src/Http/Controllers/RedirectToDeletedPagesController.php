<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Controllers;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

/** Deleted records are found in their own lists; the page that once held them all is a bookmark to the deleted pages. */
final class RedirectToDeletedPagesController
{
    public function __invoke(): RedirectResponse
    {
        return redirect()->to(DeletedRecordsMessage::url(AdminSurfaceLookup::resource(ResourceEnum::Page)));
    }

    public static function registerRoute(): void
    {
        Route::get('/recently-deleted', self::class)->name('deleted-pages');
    }
}
