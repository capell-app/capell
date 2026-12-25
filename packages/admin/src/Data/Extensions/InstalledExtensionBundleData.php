<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Extensions;

use Spatie\LaravelData\Data;

final class InstalledExtensionBundleData extends Data
{
    /**
     * @param  array<string, list<string>>  $access  package name => default roles that gained a permission of it
     * @param  list<string>  $unfinished  one sentence for each extension whose setup did not finish
     */
    public function __construct(
        public int $count,
        public array $access = [],
        public array $unfinished = [],
    ) {}
}
