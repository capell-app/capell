<?php

declare(strict_types=1);

namespace Capell\Core\Data;

use InvalidArgumentException;
use Spatie\LaravelData\Data;

/** A partial site palette. Null colours inherit the installed theme's values. */
final class SiteBrandingData extends Data
{
    public function __construct(
        public readonly ?string $primary = null,
        public readonly ?string $secondary = null,
        public readonly ?string $accent = null,
        public readonly ?string $neutral = null,
        public readonly ?string $surface = null,
        public readonly ?string $foreground = null,
    ) {
        foreach ($this->colors() as $name => $color) {
            if (! self::validColor($color)) {
                throw new InvalidArgumentException(sprintf('Site branding colour [%s] must be a three or six digit hex colour.', $name));
            }
        }
    }

    /** Ignore malformed persisted values instead of emitting them into public output. */
    public static function fromStoredColors(mixed $colors): self
    {
        $colors = is_array($colors) ? $colors : [];
        $values = [];

        foreach (['primary', 'secondary', 'accent', 'neutral', 'surface', 'foreground'] as $name) {
            $value = $colors[$name] ?? null;
            $values[$name] = is_string($value) && self::validColor($value) ? $value : null;
        }

        return new self(...$values);
    }

    /** @return array<string, string> */
    public function colors(): array
    {
        return array_filter([
            'primary' => $this->primary,
            'secondary' => $this->secondary,
            'accent' => $this->accent,
            'neutral' => $this->neutral,
            'surface' => $this->surface,
            'foreground' => $this->foreground,
        ], static fn (?string $color): bool => $color !== null);
    }

    /** @return array<string, string> */
    public function themeTokens(): array
    {
        $tokens = [];
        $colors = $this->colors();

        // Secondary belongs to the legacy palette; Theme Studio has no secondary token.
        foreach (['primary', 'accent', 'neutral', 'surface', 'foreground'] as $color) {
            if (isset($colors[$color])) {
                $tokens[$color . 'Color'] = $colors[$color];
            }
        }

        return $tokens;
    }

    private static function validColor(string $color): bool
    {
        return preg_match('/\A#(?:[a-fA-F0-9]{3}|[a-fA-F0-9]{6})\z/', $color) === 1;
    }
}
