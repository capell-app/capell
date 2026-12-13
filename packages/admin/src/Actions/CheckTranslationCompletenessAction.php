<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Data\Translations\TranslationCompletenessData;
use Capell\Core\Models\Contracts\Translatable as TranslatableContract;
use Capell\Core\Models\Translation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Calculates the completeness percentage (0-100) of a translation compared to its default translation.
 *
 * Returns null if there are no translatable fields or if all default values are blank.
 *
 * @method static int|null run(Translation $translation, array<string, mixed> $keys)
 */
class CheckTranslationCompletenessAction
{
    use AsFake;
    use AsObject;

    /**
     * Calculate the completeness percentage (0-100) of a translation.
     *
     * @param  Translation  $translation  The translation to check.
     * @param  array<string, mixed>  $keys  Schema field keys, including nested JSON paths.
     * @return int|null Percentage of completeness (0-100), or null if not computable.
     */
    public function handle(Translation $translation, array $keys): ?int
    {
        return $this->calculate($translation, $keys)->percentage;
    }

    /** @param array<string, mixed> $keys */
    public function calculate(Translation $translation, array $keys): TranslationCompletenessData
    {
        $translation->loadMissing('translatable');
        $defaultTranslation = $this->getDefaultTranslation($translation);
        if (! $defaultTranslation instanceof Translation) {
            return new TranslationCompletenessData(null, []);
        }

        $defaultAttributes = $defaultTranslation->getAttributes();
        $translatedAttributes = $translation->getAttributes();

        [$filled, $total, $missingPaths] = $this->calculateCompleteness($defaultAttributes, $translatedAttributes, $keys);

        if ($total === 0) {
            return new TranslationCompletenessData(null, []);
        }

        return new TranslationCompletenessData((int) round(($filled / $total) * 100), $missingPaths);
    }

    /**
     * @param  array<string, mixed>  $defaultAttributes
     * @param  array<string, mixed>  $translatedAttributes
     * @param  array<string, mixed>  $keys
     * @return array{int, int, list<string>}
     */
    private function calculateCompleteness(array $defaultAttributes, array $translatedAttributes, array $keys): array
    {
        $filled = 0;
        $total = 0;
        $missingPaths = [];

        foreach ($keys as $key => $subKeys) {
            if (! array_key_exists($key, $defaultAttributes)) {
                continue;
            }

            $defaultValue = $defaultAttributes[$key];
            if ($defaultValue === null) {
                continue;
            }

            if ($defaultValue === '') {
                continue;
            }

            if ($defaultValue === []) {
                continue;
            }

            $translatedValue = $translatedAttributes[$key] ?? null;

            if (is_array($subKeys)) {
                [$subFilled, $subTotal, $subMissing] = $this->calculateNestedJsonCompleteness($defaultValue, $translatedValue, $subKeys, $key);
                $filled += $subFilled;
                $total += $subTotal;
                array_push($missingPaths, ...$subMissing);
            } else {
                [$singleFilled, $singleTotal] = $this->calculateSingleValueCompleteness($defaultValue, $translatedValue);
                $filled += $singleFilled;
                $total += $singleTotal;
                if ($singleFilled < $singleTotal) {
                    $missingPaths[] = $key;
                }
            }
        }

        return [$filled, $total, $missingPaths];
    }

    private function getDefaultTranslation(Translation $translation): ?Translation
    {
        $translatable = $translation->translatable;
        if (! $translatable instanceof TranslatableContract) {
            return null;
        }

        $defaultTranslation = $translatable
            ->translations()
            ->whereRelation('language', 'default', true)
            ->first();

        return $defaultTranslation instanceof Translation ? $defaultTranslation : null;
    }

    /**
     * @return array{0:int,1:int}
     */
    private function calculateSingleValueCompleteness(mixed $defaultValue, mixed $translatedValue): array
    {
        if (in_array($defaultValue, [null, '', []], true)) {
            return [0, 0];
        }

        if (in_array($translatedValue, [null, '', []], true)) {
            return [0, 1];
        }

        return [1, 1];
    }

    /**
     * @param  array<mixed>|null  $value
     * @return array<string|int, mixed>
     */
    private function asArray(string|array|null $value): array
    {
        $attempts = 0;
        while (is_string($value) && $attempts < 3) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }

            $value = $decoded;
            $attempts++;
        }

        return $value ?? [];
    }

    /**
     * @param  array<mixed>|string|null  $defaultValue
     * @param  array<mixed>|string|null  $translatedValue
     * @param  array<array-key, mixed>  $subKeys  Nested schema keys or a legacy list of field names.
     * @return array{int, int, list<string>}
     */
    private function calculateNestedJsonCompleteness(string|array|null $defaultValue, string|array|null $translatedValue, array $subKeys, string $prefix): array
    {
        $defaultJson = $this->asArray($defaultValue);
        $translatedJson = $this->asArray($translatedValue);

        $filled = 0;
        $total = 0;
        $missingPaths = [];
        foreach ($subKeys as $subKey => $subSubKeys) {
            if (is_int($subKey) && is_string($subSubKeys)) {
                $subKey = $subSubKeys;
                $subSubKeys = null;
            }

            if (! array_key_exists($subKey, $defaultJson)) {
                continue;
            }

            $defVal = $defaultJson[$subKey];
            if ($defVal === null) {
                continue;
            }

            if ($defVal === '') {
                continue;
            }

            if ($defVal === []) {
                continue;
            }

            $transVal = $translatedJson[$subKey] ?? '';
            $path = $prefix . '.' . $subKey;
            if (is_array($subSubKeys)) {
                // Deeper fields, such as meta.editor.preset, nest again in either key shape.
                [$jsonFilled, $jsonTotal, $subMissing] = $this->calculateNestedJsonCompleteness(is_array($defVal) || is_string($defVal) ? $defVal : null, is_array($transVal) || is_string($transVal) ? $transVal : null, $subSubKeys, $path);
                $filled += $jsonFilled;
                $total += $jsonTotal;
                array_push($missingPaths, ...$subMissing);
            } else {
                [$singleFilled, $singleTotal] = $this->calculateSingleValueCompleteness($defVal, $transVal);
                $filled += $singleFilled;
                $total += $singleTotal;
                if ($singleFilled < $singleTotal) {
                    $missingPaths[] = $path;
                }
            }
        }

        return [$filled, $total, $missingPaths];
    }
}
