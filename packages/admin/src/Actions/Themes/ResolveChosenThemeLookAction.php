<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Core\Models\Theme;
use Capell\Core\Support\Install\ThemePackageCandidates;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * The colours, corners and card spacing somebody chose for a theme, here, in the visual editor or in guided setup.
 * What nobody chose is left out, so it can follow the theme.
 *
 * @method static array<string, string> run(Theme $theme)
 */
final class ResolveChosenThemeLookAction
{
    use AsFake;
    use AsObject;

    public const array COLOURS = [
        'primaryColor' => 'brand',
        'accentColor' => 'brand',
        'neutralColor' => 'brand',
        'surfaceColor' => 'surface',
        'foregroundColor' => 'surface',
    ];

    /** Each value, and the part of the theme's settings that holds it. */
    public const array PARTS = [...self::COLOURS, 'radius' => 'brand', 'cardDensity' => 'surface'];

    public const string COLOUR_PATTERN = '/\A#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i';

    /** What the form used to fill in and store without anybody choosing it. */
    private const array FORMER_DEFAULTS = [
        'primaryColor' => '#0f766e',
        'accentColor' => '#f59e0b',
        'neutralColor' => '#111827',
        'surfaceColor' => '#ffffff',
        'foregroundColor' => '#111827',
        'radius' => 'md',
        'cardDensity' => 'comfortable',
    ];

    /** Foundation is the one theme whose pages also take colours from the theme record. */
    public static function siteReadsTheRecord(Theme $theme): bool
    {
        return $theme->key === ThemePackageCandidates::FOUNDATION_KEY;
    }

    /** @return array<string, string> */
    public function handle(Theme $theme): array
    {
        // A choice is also kept where the site reads it, so one that equals a former default still counts there.
        return [...$this->valuesOnTheRecord($theme), ...$this->values($this->overrides($theme))];
    }

    /**
     * What the former form stored, as far as visitors see it. It kept colours for every theme, and only Foundation
     * shows them; its corners and card spacing were never shown by any.
     *
     * @return array<string, string>
     */
    private function valuesOnTheRecord(Theme $theme): array
    {
        $stored = [];

        foreach (self::PARTS as $key => $part) {
            $stored[$key] = data_get($theme->meta, 'editor.' . $part . '.' . $key);
        }

        $stored = array_diff_assoc($this->values($stored), self::FORMER_DEFAULTS);

        // A theme that is not installed has no pages to compare with.
        if (! resolve(ThemeRegistry::class)->has($theme->key)) {
            return $stored;
        }

        if (! self::siteReadsTheRecord($theme)) {
            return [];
        }

        $colours = array_intersect_key($stored, self::COLOURS);

        // Foundation gives a primary colour stored alone to its buttons and links too.
        return isset($colours['primaryColor']) ? ['accentColor' => $colours['primaryColor'], ...$colours] : $colours;
    }

    /** @return array<array-key, mixed> */
    private function overrides(Theme $theme): array
    {
        try {
            $overrides = resolve(ThemeStudioSettings::class)->themeOverrides[$theme->key] ?? null;
        } catch (Throwable) {
            return [];
        }

        return is_array($overrides) ? $overrides : [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     */
    private function values(array $values): array
    {
        $kept = [];

        foreach (array_keys(self::PARTS) as $key) {
            $value = $values[$key] ?? null;

            if (! is_string($value)) {
                continue;
            }

            if ($value === '') {
                continue;
            }

            if (! isset(self::COLOURS[$key])) {
                $kept[$key] = $value;
            } elseif (preg_match(self::COLOUR_PATTERN, $value) === 1) {
                $kept[$key] = strtolower($value);
            }
        }

        return $kept;
    }
}
