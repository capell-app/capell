<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures;

use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;

final class ThrowingActionFixtureFilamentWidget extends Widget
{
    protected string $view = 'capell-admin::widgets.stub';

    public function refreshFigures(): never
    {
        throw new RuntimeException('The action failed.');
    }

    public function openMissingRecord(): never
    {
        throw new ModelNotFoundException;
    }
}
