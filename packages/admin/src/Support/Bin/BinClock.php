<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Bin;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;
use Throwable;

/**
 * Remembers since when this site clears each kind of record from its bin. What was in the bin before then counts as
 * deleted at that moment, so an update, or a package that arrives later, never takes away something older at once.
 * Without the date nothing of that kind is cleared.
 */
final class BinClock
{
    private const string GROUP = 'capell_bin';

    /** @param  class-string<Model>  $kind */
    public static function since(string $kind): ?CarbonImmutable
    {
        $since = self::stored()[$kind] ?? null;

        if (! is_string($since)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($since);
        } catch (Throwable) {
            return null;
        }
    }

    /** Starts the time of every kind now, also of one whose time had started. */
    public static function start(): void
    {
        self::stop();
        self::follow(Bin::models());
    }

    /**
     * Starts the time of each kind that is new here, and forgets a kind whose package is gone.
     *
     * @param  list<class-string<Model>>  $kinds
     */
    public static function follow(array $kinds): void
    {
        foreach (array_diff(array_keys(self::stored()), $kinds) as $gone) {
            self::settings()->deleteProperty(self::GROUP, $gone);
        }

        foreach ($kinds as $kind) {
            if (self::since($kind) instanceof CarbonImmutable) {
                continue;
            }

            self::settings()->deleteProperty(self::GROUP, $kind);
            self::settings()->createProperty(self::GROUP, $kind, Date::now()->toIso8601String());
        }
    }

    /** Forgets the dates, so that the full time runs again when the clearing is switched on later. */
    public static function stop(): void
    {
        foreach (array_keys(self::stored()) as $kind) {
            self::settings()->deleteProperty(self::GROUP, $kind);
        }
    }

    /** @return array<string, mixed> the stored dates by the kind they are for */
    private static function stored(): array
    {
        return self::settings()->getPropertiesInGroup(self::GROUP);
    }

    private static function settings(): SettingsRepository
    {
        return SettingsRepositoryFactory::create();
    }
}
