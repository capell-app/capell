<?php

declare(strict_types=1);

namespace Capell\Core\Casts;

use Capell\Core\Support\Json\JsonEquivalence;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Areas of a layout, keyed by name, in the order somebody gave them.
 *
 * MySQL sorts the keys of a JSON object when it stores it, so the order of the keys cannot carry the order of the areas.
 * Each stored area therefore holds its own position. Code that reads the attribute gets the areas in that order, without
 * the position, exactly as they were given. Areas stored before positions existed keep the order the database returns.
 *
 * @implements CastsAttributes<array<array-key, mixed>|null, array<array-key, mixed>|string|null>
 */
final class OrderedAreas implements CastsAttributes
{
    public const string POSITION = 'position';

    /**
     * The areas with their positions, for a copy that is kept as JSON somewhere else. Giving such a copy back to the
     * attribute restores the order, whatever the database did to the keys in between.
     *
     * @param  array<array-key, mixed>  $areas
     * @return array<array-key, mixed>
     */
    public static function withPositions(array $areas): array
    {
        $position = 0;

        return array_map(
            static function (mixed $area) use (&$position): mixed {
                $current = $position++;

                return is_array($area) ? [...$area, self::POSITION => $current] : $area;
            },
            self::inOrder($areas),
        );
    }

    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $areas = $this->decode($value);

        return $areas === null ? null : self::inOrder($areas);
    }

    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        $areas = $this->decode($value);

        return $areas === null ? null : json_encode(self::withPositions($areas), JSON_THROW_ON_ERROR);
    }

    /** The order of the areas is a change. The order of the settings inside one is not: MySQL sorts those too. */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        $first = $this->get($model, $key, $firstValue, []);
        $second = $this->get($model, $key, $secondValue, []);

        if ($first === null || $second === null) {
            return $first === $second;
        }

        return array_keys($first) === array_keys($second)
            && JsonEquivalence::equivalent(json_encode($first, JSON_THROW_ON_ERROR), json_encode($second, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $areas
     * @return array<array-key, mixed>
     */
    private static function inOrder(array $areas): array
    {
        // Areas added by code that writes the column itself have no position yet. They follow the ones that do.
        uasort($areas, static fn (mixed $one, mixed $other): int => self::position($one) <=> self::position($other));

        return array_map(
            static fn (mixed $area): mixed => is_array($area) ? array_diff_key($area, [self::POSITION => true]) : $area,
            $areas,
        );
    }

    private static function position(mixed $area): int
    {
        $position = is_array($area) ? ($area[self::POSITION] ?? null) : null;

        return is_int($position) ? $position : PHP_INT_MAX;
    }

    /** @return array<array-key, mixed>|null */
    private function decode(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : null;
    }
}
