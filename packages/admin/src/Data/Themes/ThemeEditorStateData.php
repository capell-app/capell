<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Themes;

use Capell\Admin\Actions\Themes\ResolveThemeEditorSchemaAction;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Typography\ThemeFontCatalogue;
use Spatie\LaravelData\Data;

final class ThemeEditorStateData extends Data
{
    /** The site reads the fonts among the tokens. */
    public const array FONTS = ['headingFont', 'bodyFont'];

    /**
     * @param  array<string, mixed>  $preset
     * @param  array<string, mixed>  $brand
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $surface
     * @param  array<string, mixed>  $footer
     * @param  array<string, mixed>  $assets
     * @param  array<string, mixed>  $advanced
     * @param  array<string, mixed>  $tokens
     * @param  array<string, mixed>  $admin
     */
    public function __construct(
        public array $preset,
        public array $brand,
        public array $header,
        public array $surface,
        public array $footer,
        public array $assets,
        public array $advanced,
        public array $tokens,
        public array $admin,
    ) {}

    /** The colours, fonts and corners stay empty: a theme has its own, and only what somebody chooses is stored. */
    public static function defaults(?ThemeDefinitionData $definition = null): self
    {
        $activePreset = $definition?->presets[0]->key ?? 'default';

        return new self(
            preset: [
                'active' => $activePreset,
            ],
            brand: [
                'primaryColor' => null,
                'accentColor' => null,
                'neutralColor' => null,
                'radius' => null,
            ],
            header: [
                'enabled' => true,
                'component' => null,
                'position' => 'sticky',
                'overHero' => false,
            ],
            surface: [
                'surfaceColor' => null,
                'foregroundColor' => null,
                'container' => 'lg',
                'headingScale' => 'balanced',
                'cardDensity' => null,
            ],
            footer: [
                'enabled' => true,
                'component' => null,
                'copy' => null,
            ],
            assets: [
                'paths' => array_values($definition->assets ?? []),
                'buildPath' => null,
            ],
            advanced: [
                'customCss' => '',
                'metaTags' => '',
                'mainClass' => '',
                'roundedImages' => false,
            ],
            tokens: [],
            admin: [
                'description' => $definition?->description,
                'icon' => 'heroicon-o-swatch',
                'image' => null,
                'preview' => [
                    'device' => 'desktop',
                    'colorMode' => 'light',
                ],
            ],
        );
    }

    public static function forTheme(Theme $theme, ?ThemeDefinitionData $definition = null): self
    {
        $defaults = self::defaults($definition);

        return new self(
            preset: self::mergeSection($defaults->preset, data_get($theme->meta, 'editor.preset')),
            brand: self::mergeSection($defaults->brand, data_get($theme->meta, 'editor.brand')),
            header: self::mergeSection($defaults->header, data_get($theme->meta, 'editor.header')),
            surface: self::mergeSection($defaults->surface, data_get($theme->meta, 'editor.surface')),
            footer: self::mergeSection($defaults->footer, data_get($theme->meta, 'editor.footer')),
            assets: self::mergeSection($defaults->assets, data_get($theme->meta, 'editor.assets')),
            advanced: self::mergeSection($defaults->advanced, data_get($theme->meta, 'editor.advanced')),
            tokens: self::tokenSelections($definition, data_get($theme->meta, 'editor.tokens')),
            admin: self::mergeSection($defaults->admin, data_get($theme->admin, 'editor')),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function metaEditor(): array
    {
        return [
            'preset' => $this->preset,
            'brand' => $this->brand,
            'header' => $this->header,
            'surface' => $this->surface,
            'footer' => $this->footer,
            'assets' => $this->assets,
            'advanced' => $this->advanced,
            'tokens' => $this->tokens,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function adminEditor(): array
    {
        return $this->admin;
    }

    /**
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private static function mergeSection(array $defaults, mixed $state): array
    {
        return [
            ...$defaults,
            ...(is_array($state) ? $state : []),
        ];
    }

    /** @return array<string, string> */
    private static function tokenSelections(?ThemeDefinitionData $definition, mixed $state): array
    {
        if (! is_array($state)) {
            return [];
        }

        $tokens = $definition instanceof ThemeDefinitionData
            ? resolve(ResolveThemeEditorSchemaAction::class)->handle($definition)->tokensByKey()
            : [];

        return collect($state)
            ->filter(fn (mixed $value, mixed $key): bool => is_string($key)
                && (isset($tokens[$key])
                    ? $tokens[$key]->accepts($value)
                    : in_array($key, self::FONTS, true) && is_string($value) && ThemeFontCatalogue::has($value)))
            ->map(fn (mixed $value): string => (string) $value)
            ->all();
    }
}
