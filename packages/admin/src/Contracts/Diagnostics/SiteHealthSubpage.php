<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Diagnostics;

/**
 * Keeps an operational extension page in native navigation beneath Site Health.
 * The page supplies its navigation group, parent and access checks. Other
 * registered extension pages are left out of the menu.
 */
interface SiteHealthSubpage {}
