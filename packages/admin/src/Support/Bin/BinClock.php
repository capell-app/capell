<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Bin;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;
use Throwable;

/**
 * Remembers since when this site clears its bin. What was in the bin before then counts as deleted at that moment, so
 * an update that brings the clearing never takes away something older at once. Without the date nothing is cleared.
 */
final class BinClock
{
    private const string GROUP = 'capell_bin';

    private const string NAME = 'clears_since';

    public static function since(): ?CarbonImmutable
    {
        $settings = self::settings();
        $since = $settings->checkIfPropertyExists(self::GROUP, self::NAME) ? $settings->getPropertyPayload(self::GROUP, self::NAME) : null;

        if (! is_string($since)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($since);
        } catch (Throwable) {
            return null;
        }
    }

    public static function start(): void
    {
        self::stop();
        self::settings()->createProperty(self::GROUP, self::NAME, Date::now()->toIso8601String());
    }

    /** Forgets the date, so that the full time runs again when the clearing is switched on later. */
    public static function stop(): void
    {
        self::settings()->deleteProperty(self::GROUP, self::NAME);
    }

    private static function settings(): SettingsRepository
    {
        return SettingsRepositoryFactory::create();
    }
}
