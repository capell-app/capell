<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Support\Enums\EnumPresentationRegistry;
use Capell\Core\Enums\CacheTime;
use Override;

class CacheTimeSelect extends CapellSelect
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.cache_time'))
            ->helperText(__('capell-admin::generic.cache_time_info'))
            ->options(resolve(EnumPresentationRegistry::class)->options(CacheTime::class));
    }
}
