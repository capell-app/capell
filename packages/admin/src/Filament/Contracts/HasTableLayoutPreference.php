<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Contracts;

use Capell\Admin\Enums\TableLayoutEnum;

/** A table page whose rows-or-cards layout is remembered per person. */
interface HasTableLayoutPreference
{
    public function tableLayout(): TableLayoutEnum;

    public function switchTableLayout(): void;
}
