<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Settings;

use Capell\Admin\Support\Livewire\FormMerge;
use Capell\Admin\Support\Livewire\NewerSave;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\LaravelSettings\Settings;

/**
 * Who chose which setting. A stored setting does not say, and Capell and its packages store settings by themselves
 * too. Only what a person chose is noted, in the activity log and without the value, which can be a secret.
 *
 * A place where somebody chooses a setting saves it through here, or with SaveSettingsAction, which does.
 */
final class SettingsSaves
{
    public const string LOG_NAME = 'settings';

    /**
     * Saves settings and notes which of them the signed-in person changed.
     *
     * @param  Closure(): mixed  $save
     */
    public static function chosen(Settings $settings, Closure $save): void
    {
        $before = $settings->toArray();
        $save();
        $person = auth()->user();
        $changed = array_keys(array_filter(
            $settings->toArray(),
            // An empty list that was stored as nothing before is nobody's choice.
            static fn (mixed $value, string $name): bool => FormMerge::remember([$value]) !== FormMerge::remember([$before[$name] ?? null]),
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($changed === [] || ! $person instanceof Model || ! self::areNoted()) {
            return;
        }

        activity(self::LOG_NAME)
            ->causedBy($person)
            ->event('updated')
            ->withProperties(['settings' => array_map(static fn (string $name): string => $settings::group() . '.' . $name, $changed)])
            ->log((string) __('capell-admin::activity.settings_changed', ['settings' => implode(', ', array_map(Str::headline(...), $changed))]));
    }

    /**
     * The settings behind the fields of a form. A field with a name of its own can stand for any setting of the group.
     *
     * @param  class-string  $settingsClass
     * @param  array<array-key, string>  $fields
     * @return list<string>
     */
    public static function behind(string $settingsClass, array $fields): array
    {
        if (! is_subclass_of($settingsClass, Settings::class)) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (string $field): string => $settingsClass::group() . '.' . (property_exists($settingsClass, $field) ? $field : ''),
            $fields,
        )));
    }

    /** The last note there is, to ask later what came after it. */
    public static function lastNote(): int
    {
        return self::areNoted() ? (int) self::notes()->max('id') : 0;
    }

    /**
     * The last time a person chose one of these after that note, or null when only programs stored them.
     *
     * @param  list<string>  $settings  such as "core.default_image_source", or "core." for the whole group
     */
    public static function since(int $note, array $settings): ?NewerSave
    {
        // Without notes nobody can say whether it was a person, so it is asked.
        if (! self::areNoted()) {
            return NewerSave::by(null, null);
        }

        $found = self::notes()
            ->where('log_name', self::LOG_NAME)
            ->where('id', '>', $note)
            ->lazyByIdDesc(100)
            ->first(static fn (Model $entry): bool => array_any(
                (array) (ActivityLogCompat::properties($entry)['settings'] ?? []),
                static fn (mixed $changed): bool => is_string($changed) && Str::startsWith($changed . '.', array_map(static fn (string $setting): string => rtrim($setting, '.') . '.', $settings)),
            ));

        if (! $found instanceof Model) {
            return null;
        }

        $person = $found->loadMissing('causer')->getRelationValue('causer');

        return NewerSave::by($person instanceof Authenticatable ? $person : null, $found->getAttribute('created_at'));
    }

    private static function areNoted(): bool
    {
        return (bool) config('activitylog.enabled', true) && resolve(RuntimeSchemaState::class)->hasTable(new (ActivityLogCompat::activityModelClass())()->getTable());
    }

    /** @return Builder<Model> */
    private static function notes(): Builder
    {
        return ActivityLogCompat::activityModelClass()::query();
    }
}
