<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/**
 * Where a report is reached from. There is no separate reports destination in the
 * sidebar: a report about pages is opened from the Pages list, one about the site
 * from the health screen, and one about traffic or growth from Grow.
 */
enum ReportHomeEnum: string
{
    case Pages = 'pages';
    case Health = 'health';
    case Grow = 'grow';
}
