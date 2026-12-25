<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Actions\Upgrade\CheckPackagistForUpdatesAction;
use Capell\Admin\Settings\AdminSettings;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Nothing leaves the site until its owner has agreed: in Settings, in the configuration, or by pressing the button
 * that says what is asked.
 */
class CheckForUpdatesAction
{
    use AsFake;
    use AsObject;

    public static function isTurnedOn(): bool
    {
        $configured = self::configuredChoice();

        if ($configured !== null) {
            return $configured;
        }

        try {
            return AdminSettings::instance()->check_for_updates;
        } catch (Throwable) {
            // The setting is not stored until capell:upgrade has run.
            return false;
        }
    }

    /** What the configuration decides, or null when the setting does. */
    public static function configuredChoice(): ?bool
    {
        $configured = config('capell-admin.upgrades.api_enabled');

        return $configured === null || $configured === ''
            ? null
            : filter_var($configured, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    public function handle(bool $askedByPerson = false): bool
    {
        // "Off" in the server configuration holds for the button as well: the button stands in for the setting,
        // not for whoever runs the server.
        if (self::configuredChoice() === false || (! $askedByPerson && ! self::isTurnedOn())) {
            return false;
        }

        return CheckPackagistForUpdatesAction::run() === true;
    }
}
