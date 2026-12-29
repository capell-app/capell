<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/** The channels Capell brings. An extension or the site registers further ones in NotificationChannelRegistry. */
enum NotificationChannelEnum: string
{
    /** The bell in the admin. */
    case Capell = 'capell';
    case Mail = 'mail';
    case Slack = 'slack';
}
