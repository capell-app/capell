<?php

declare(strict_types=1);

namespace Capell\Admin\Observers;

use Capell\Admin\Enums\CacheEnum;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\AfterSave;
use Illuminate\Support\Facades\Cache;

class LayoutObserver
{
    public function saved(Layout $layout): void
    {
        $this->forgetSiteTabs();
    }

    public function deleted(Layout $layout): void
    {
        $this->forgetSiteTabs();
    }

    private function forgetSiteTabs(): void
    {
        $key = CacheEnum::siteTabs(Site::class, 'layouts');

        resolve(AfterSave::class)->once('admin.' . $key, static fn () => Cache::forget($key));
    }
}
