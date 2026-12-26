<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Widgets;

use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;

/** A notice above the page form that goes while the form is open, as the one about a stored copy does on publishing. */
class PassingNoticeWidget extends Widget
{
    public static bool $shows = true;

    // It loads after the page, so the page's own test sees its place and never draws this.
    protected string $view = 'capell-admin::never-drawn';

    public static function showsForRecord(Model $record): bool
    {
        return self::$shows;
    }
}
