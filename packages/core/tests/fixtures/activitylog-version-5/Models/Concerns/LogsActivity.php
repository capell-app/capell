<?php

declare(strict_types=1);

namespace Spatie\Activitylog\Models\Concerns;

use Spatie\Activitylog\Support\LogOptions;

trait LogsActivity
{
    protected ?LogOptions $activitylogOptions = null;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults();
    }

    public function optionsInUse(): LogOptions
    {
        return $this->activitylogOptions = $this->getActivitylogOptions();
    }
}
