<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Configurators\Themes;

use Capell\Admin\Actions\Themes\ResolveChosenThemeLookAction;
use Capell\Admin\Actions\Themes\ResolveThemeDefinitionsAction;
use Capell\Admin\Actions\Themes\ResolveThemeEditorSchemaAction;
use Capell\Admin\Actions\Themes\ResolveThemeOwnLookAction;
use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\ConfiguratorTypeEnumInterface;
use Capell\Admin\Contracts\Extenders\ThemeSchemaExtender;
use Capell\Admin\Data\Themes\ThemeEditorContextData;
use Capell\Admin\Data\Themes\ThemeEditorGroupData;
use Capell\Admin\Data\Themes\ThemeEditorTokenData;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\SchemaExtenderEnum;
use Capell\Admin\Enums\ThemeContainerWidthEnum;
use Capell\Admin\Enums\ThemeEditorColorModeEnum;
use Capell\Admin\Enums\ThemeEditorHeaderPositionEnum;
use Capell\Admin\Enums\ThemeEditorPreviewDeviceEnum;
use Capell\Admin\Enums\ThemeStudioCardDensityEnum;
use Capell\Admin\Enums\ThemeStudioRadiusEnum;
use Capell\Admin\Filament\Components\Forms\DefaultToggle;
use Capell\Admin\Filament\Components\Forms\IconPicker;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Components\Forms\StatusToggle;
use Capell\Admin\Filament\Components\Forms\Theme\DetailsSchema;
use Capell\Admin\Filament\Components\Forms\Theme\ThemeColorPicker;
use Capell\Admin\Filament\Concerns\HasConfigurator;
use Capell\Admin\Support\Configurators\ConfiguratorResolver;
use Capell\Admin\Support\Themes\ThemeEditorExtensionRegistry;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Assets\ThemeTokenValidator;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Core\ThemeStudio\Typography\ThemeFontCatalogue;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class FoundationThemeConfigurator implements ConfiguratorInterface
{
    use HasConfigurator;

    protected static ConfiguratorTypeEnumInterface $configuratorType = ConfiguratorTypeEnum::Theme;

    /** @var array<string, array<string, mixed>> */
    private array $ownLooks = [];

    public static function getKey(): string
    {
        return 'Default';
    }

    /** @return iterable<int, mixed> */
    public static function getExtenders(): iterable
    {
        return app()->tagged(SchemaExtenderEnum::Theme->value);
    }

    /** @return array<int, mixed> */
    public function make(Schema $schema): array
    {
        // A new theme needs its name first; for a theme that is there, the name is a rare thing to change.
        $isNew = $schema->isCreating() || in_array($schema->getOperation(), ['create', 'createOption', 'replicate'], true);

        return [
            ...($isNew ? DetailsSchema::make($schema) : []),
            Hidden::make('blueprint_id')
                ->default(fn (): int|string|null => $schema->isCreating() ? $this->resolveTypeId() : null)
                ->dehydrated($schema->isCreating()),
            Grid::make(['@lg' => 5])
                ->columnSpanFull()
                ->schema([
                    Grid::make()
                        ->columnSpan(['@lg' => 3])
                        ->schema([
                            $this->coloursSection($schema),
                            $this->fontsSection($schema),
                            $this->headerSection(),
                            ...$this->schemaDrivenSections($schema),
                            $this->footerSection(),
                            ...$this->packageExtensionSections($schema),
                        ]),
                    Section::make(__('capell-admin::theme-library.actions.preview'))
                        ->columnSpan(['@lg' => 2])
                        ->schema([
                            Grid::make(['@sm' => 2])
                                ->schema([
                                    Select::make('admin.editor.preview.device')
                                        ->label(__('capell-admin::theme-editor.fields.preview_device'))
                                        ->options(ThemeEditorPreviewDeviceEnum::options())
                                        ->default('desktop')
                                        ->live()
                                        ->native(false),
                                    Select::make('admin.editor.preview.colorMode')
                                        ->label(__('capell-admin::theme-editor.fields.preview_color_mode'))
                                        ->options(ThemeEditorColorModeEnum::options())
                                        ->default('light')
                                        ->live()
                                        ->native(false),
                                ]),
                            View::make('capell-admin::filament.forms.theme-editor-preview'),
                        ]),
                ]),
            Section::make(__('capell-admin::generic.layout_impact_preview'))
                ->description(__('capell-admin::generic.theme_impact_preview_description'))
                ->columnSpanFull()
                ->hiddenOn(['create', 'createOption', 'replicate'])
                ->schema([
                    View::make('capell-admin::filament.forms.layout-impact-preview')
                        ->columnSpanFull(),
                ]),
            Section::make(__('capell-admin::theme-editor.sections.advanced'))
                ->description(__('capell-admin::theme-editor.descriptions.advanced'))
                ->columnSpanFull()
                ->collapsed()
                ->schema([
                    ...($isNew ? [] : DetailsSchema::make($schema)),
                    $this->quickSetupSection($schema),
                    // Quieter words in one theme, a tint behind sections in another: it has no name that is true for all.
                    Grid::make()
                        ->columnSpanFull()
                        ->statePath('meta.editor')
                        ->schema([
                            $this->colourField($schema, 'neutralColor', __('capell-admin::theme-editor.fields.neutral_color'))
                                ->helperText(__('capell-admin::theme-editor.help.neutral_color')),
                        ]),
                    $this->assetsSection(),
                    $this->developerSection($schema),
                    Grid::make()
                        ->columnSpanFull()
                        ->schema([
                            DefaultToggle::make('default'),
                            StatusToggle::make('status')
                                ->inline(),
                        ]),
                ]),
        ];
    }

    protected function quickSetupSection(Schema $schema): Section
    {
        return Section::make(__('capell-admin::theme-editor.sections.quick_setup'))
            ->description(__('capell-admin::theme-editor.descriptions.quick_setup'))
            ->columns(['@sm' => 2])
            ->schema([
                Select::make('meta.editor.preset.active')
                    ->label(__('capell-admin::theme-library.labels.presets'))
                    ->options(fn (): array => $this->presetOptions($this->schemaRecord($schema)))
                    ->default(fn (): string => array_key_first($this->presetOptions($this->schemaRecord($schema))) ?? 'default')
                    ->helperText(__('capell-admin::theme-library.help.preset'))
                    ->dehydrated(fn (): bool => $this->presetOptions($this->schemaRecord($schema)) !== [])
                    ->live()
                    ->afterStateUpdated(function (mixed $state, mixed $old, Get $get, Set $set) use ($schema): void {
                        $this->followPreset($this->ownLook($schema, $old), $this->ownLook($schema, $state), $get, $set);
                    })
                    ->native(false),
                IconPicker::make('admin.editor.icon'),
                Textarea::make('admin.editor.description')
                    ->label(__('capell-admin::form.theme_description'))
                    ->helperText(__('capell-admin::form.theme_description_helper'))
                    ->rows(3)
                    ->maxLength(500)
                    ->columnSpanFull(),
                MediaLibraryFileUpload::make('admin.editor.image')
                    ->label(__('capell-admin::form.preview_image')),
            ]);
    }

    protected function coloursSection(Schema $schema): Section
    {
        $colours = [
            $this->colourField($schema, 'primaryColor', __('capell-admin::theme-editor.fields.primary_color'))
                ->afterStateUpdated(function (mixed $state, mixed $old, Get $get, Set $set) use ($schema): void {
                    $this->accentFollowsPrimary($schema, $state, $old, $get, $set);
                }),
            $this->colourField($schema, 'accentColor', __('capell-admin::theme-editor.fields.accent_color')),
        ];

        if ($this->showsPageSettings($schema)) {
            $colours[] = $this->colourField($schema, 'surfaceColor', __('capell-admin::theme-editor.fields.surface_color'));
            $colours[] = $this->colourField($schema, 'foregroundColor', __('capell-admin::theme-editor.fields.foreground_color'));
        }

        return Section::make(__('capell-admin::theme-editor.sections.colours'))
            ->description(__('capell-admin::theme-editor.descriptions.colours'))
            ->statePath('meta.editor')
            ->columns(['@sm' => 2])
            ->schema($colours);
    }

    protected function fontsSection(Schema $schema): Section
    {
        return Section::make(__('capell-admin::theme-editor.sections.fonts'))
            ->statePath('meta.editor')
            ->columns(['@sm' => 2])
            ->schema([
                $this->fontField($schema, 'headingFont', __('capell-admin::theme-editor.fields.heading_font')),
                $this->fontField($schema, 'bodyFont', __('capell-admin::theme-editor.fields.body_font')),
                Select::make('brand.radius')
                    ->label(__('capell-admin::theme-editor.fields.radius'))
                    ->options(ThemeStudioRadiusEnum::options())
                    ->placeholder(fn (Get $get): string => $this->ownChoice($schema, $get('preset.active'), 'radius', ThemeStudioRadiusEnum::options()))
                    ->live(),
            ]);
    }

    protected function headerSection(): Section
    {
        return Section::make(__('capell-admin::theme-editor.sections.header'))
            ->description(__('capell-admin::theme-editor.descriptions.header'))
            ->statePath('meta.editor.header')
            ->columns(['@sm' => 2])
            ->schema([
                Checkbox::make('enabled')
                    ->label(__('capell-admin::theme-editor.fields.enabled'))
                    ->default(true)
                    ->live(),
                Select::make('position')
                    ->label(__('capell-admin::theme-editor.fields.position'))
                    ->options(ThemeEditorHeaderPositionEnum::options())
                    ->live(),
                Checkbox::make('overHero')
                    ->label(__('capell-admin::theme-editor.fields.over_hero'))
                    ->live(),
                TextInput::make('component')
                    ->label(__('capell-admin::theme-editor.fields.component'))
                    ->live(debounce: 400),
            ]);
    }

    protected function pageSection(Schema $schema): Section
    {
        $densities = [];

        foreach (ThemeStudioCardDensityEnum::cases() as $density) {
            $densities[$density->value] = $density->getLabel();
        }

        return Section::make(__('capell-admin::theme-editor.sections.surface'))
            ->description(__('capell-admin::theme-editor.descriptions.surface'))
            ->statePath('meta.editor')
            ->columns(['@sm' => 2])
            ->schema([
                Select::make('surface.container')
                    ->label(__('capell-admin::form.container'))
                    ->options(ThemeContainerWidthEnum::options())
                    ->default('lg')
                    ->live(),
                Select::make('surface.cardDensity')
                    ->label(__('capell-admin::theme-editor.fields.card_density'))
                    ->options($densities)
                    ->placeholder(fn (Get $get): string => $this->ownChoice($schema, $get('preset.active'), 'cardDensity', $densities))
                    ->live(),
            ]);
    }

    /** @return array<int, Section> */
    protected function schemaDrivenSections(Schema $schema): array
    {
        if ($this->showsPageSettings($schema)) {
            return [$this->pageSection($schema)];
        }

        $groups = $this->controlGroups($schema);

        $sections = [];

        foreach ($groups as $group) {
            $controls = [];

            foreach ($group->tokens as $token) {
                $controls[] = $this->tokenControl($token);
            }

            $sections[] = Section::make($group->label)
                ->description(__('capell-admin::theme-editor.descriptions.schema_group'))
                ->statePath('meta.editor.tokens')
                ->columns(['@sm' => 2])
                ->schema($controls);
        }

        return $sections;
    }

    protected function tokenControl(ThemeEditorTokenData $token): Select
    {
        $options = $token->optionsByValue();

        return Select::make($token->key)
            ->label($token->label)
            ->options($options)
            ->placeholder(__('capell-admin::theme-editor.options.use_preset'))
            ->rules([Rule::in(array_keys($options))])
            ->dehydrated(fn (mixed $state): bool => filled($state))
            ->live()
            ->native(false);
    }

    protected function footerSection(): Section
    {
        return Section::make(__('capell-admin::theme-editor.sections.footer'))
            ->description(__('capell-admin::theme-editor.descriptions.footer'))
            ->statePath('meta.editor.footer')
            ->columns(['@sm' => 2])
            ->schema([
                Checkbox::make('enabled')
                    ->label(__('capell-admin::theme-editor.fields.enabled'))
                    ->default(true)
                    ->live(),
                TextInput::make('component')
                    ->label(__('capell-admin::theme-editor.fields.component'))
                    ->live(debounce: 400),
                Textarea::make('copy')
                    ->label(__('capell-admin::theme-editor.fields.footer_copy'))
                    ->rows(2)
                    ->columnSpanFull()
                    ->live(debounce: 400),
            ]);
    }

    protected function assetsSection(): Section
    {
        return Section::make(__('capell-admin::theme-editor.sections.assets'))
            ->description(__('capell-admin::theme-editor.descriptions.assets'))
            ->statePath('meta.editor.assets')
            ->schema([
                Textarea::make('paths')
                    ->label(__('capell-admin::theme-editor.fields.asset_paths'))
                    ->helperText(__('capell-admin::theme-editor.help.asset_paths'))
                    ->dehydrateStateUsing(fn (mixed $state): array => collect(explode("\n", is_string($state) ? $state : ''))
                        ->map(fn (string $asset): string => trim($asset))
                        ->filter()
                        ->values()
                        ->all())
                    ->formatStateUsing(fn (mixed $state): string => is_array($state) ? implode("\n", $state) : (string) $state)
                    ->live(debounce: 400),
                TextInput::make('buildPath')
                    ->label(__('capell-admin::theme-editor.fields.build_path'))
                    ->helperText(__('capell-admin::theme-editor.help.build_path'))
                    ->live(debounce: 400),
            ]);
    }

    protected function developerSection(Schema $schema): Section
    {
        $components = [
            TextInput::make('mainClass')
                ->label(__('capell-admin::form.main_class')),
            Checkbox::make('roundedImages')
                ->label(__('capell-admin::form.rounded_images'))
                ->inline(),
            CodeEditor::make('metaTags')
                ->label(__('capell-admin::form.meta_tags'))
                ->columnSpanFull(),
            CodeEditor::make('customCss')
                ->label(__('capell-admin::form.custom_css'))
                ->columnSpanFull()
                ->live(debounce: 500),
        ];

        foreach (static::getExtenders() as $extender) {
            if ($extender instanceof ThemeSchemaExtender) {
                $components = $extender->extendSettingsComponents($schema, $components);
            }
        }

        return Section::make(__('capell-admin::theme-editor.sections.developer'))
            ->description(__('capell-admin::theme-editor.descriptions.developer'))
            ->statePath('meta.editor.advanced')
            ->columns(['@sm' => 2])
            ->schema($components);
    }

    /** @return array<int, Section> */
    protected function packageExtensionSections(Schema $schema): array
    {
        $record = $schema->getRecord();

        if (! $record instanceof Theme) {
            return [];
        }

        $context = ThemeEditorContextData::forTheme($record, $this->themeDefinition($record));

        return resolve(ThemeEditorExtensionRegistry::class)
            ->forContext($context)
            ->flatMap(fn (mixed $extension): array => $extension->editorSections($context))
            ->filter(fn (mixed $section): bool => $section instanceof Section)
            ->values()
            ->all();
    }

    protected function resolveTypeId(): int|string|null
    {
        $resolver = resolve(ConfiguratorResolver::class);

        if (filled($this->context?->typeKey)) {
            return $resolver->resolveTypeByKey($this->context->typeKey, ConfiguratorTypeEnum::Theme)->getKey();
        }

        return $resolver->resolveDefaultType(ConfiguratorTypeEnum::Theme)->getKey();
    }

    private function colourField(Schema $schema, string $key, string $label): ThemeColorPicker
    {
        return ThemeColorPicker::make(ResolveChosenThemeLookAction::PARTS[$key] . '.' . $key)
            ->label($label)
            ->helperText(fn (ThemeColorPicker $component, Get $get): ?string => $key === 'surfaceColor' || ! $component->isChosen()
                ? null
                : $this->readingWarning($component->getState(), $get('surface.surfaceColor') ?? $this->ownLook($schema, $get('preset.active'))['surfaceColor'] ?? null))
            ->ownColourUsing(fn (Get $get): mixed => $this->ownLook($schema, $get('preset.active'))[$key] ?? null);
    }

    /** Visitors get another colour in place of one that fades into the page. */
    private function readingWarning(mixed $colour, mixed $background): ?string
    {
        if (! is_string($colour) || preg_match(ResolveChosenThemeLookAction::COLOUR_PATTERN, $colour) !== 1) {
            return null;
        }

        if (! is_string($background) || preg_match(ResolveChosenThemeLookAction::COLOUR_PATTERN, $background) !== 1) {
            return null;
        }

        return (new ThemeTokenValidator)->contrastIssues($colour, $background) === []
            ? null
            : (string) __('capell-admin::theme-editor.help.hard_to_read');
    }

    /**
     * Foundation draws its buttons and links in the accent, so an accent nobody chose goes along with the primary
     * colour, as in guided setup. The form shows it at once, and the accent can still be given back to the theme.
     */
    private function accentFollowsPrimary(Schema $schema, mixed $primary, mixed $before, Get $get, Set $set): void
    {
        $record = $this->schemaRecord($schema);

        if (! $record instanceof Theme || ! ResolveChosenThemeLookAction::siteReadsTheRecord($record)) {
            return;
        }

        $own = $this->ownLook($schema, $get('preset.active'));
        $accent = $get('brand.accentColor');

        if (filled($accent) && ! $this->isSameColour($accent, $own['accentColor'] ?? null) && ! $this->isSameColour($accent, $before)) {
            return;
        }

        $set('brand.accentColor', $this->isSameColour($primary, $own['primaryColor'] ?? null) ? ($own['accentColor'] ?? null) : $primary);
    }

    private function isSameColour(mixed $first, mixed $second): bool
    {
        return is_string($first) && is_string($second) && strcasecmp($first, $second) === 0;
    }

    private function fontField(Schema $schema, string $key, string $label): Select
    {
        return Select::make('tokens.' . $key)
            ->label($label)
            ->options(ThemeFontCatalogue::options())
            ->in(array_keys(ThemeFontCatalogue::all()))
            ->placeholder(fn (Get $get): string => $this->ownChoice($schema, $get('preset.active'), $key, ThemeFontCatalogue::options()))
            ->live();
    }

    /**
     * The empty choice of a list, which names what the theme has by itself.
     *
     * @param  array<array-key, mixed>  $options
     */
    private function ownChoice(Schema $schema, mixed $preset, string $key, array $options): string
    {
        $own = $this->ownLook($schema, $preset)[$key] ?? null;
        $name = is_string($own) ? ($options[$own] ?? null) : null;

        return is_string($name)
            ? (string) __('capell-admin::theme-editor.options.themes_own_named', ['name' => $name])
            : (string) __('capell-admin::theme-editor.options.themes_own');
    }

    /**
     * What the theme has by itself in this preset.
     *
     * @return array<string, mixed>
     */
    private function ownLook(Schema $schema, mixed $preset): array
    {
        $record = $this->schemaRecord($schema);

        if (! $record instanceof Theme) {
            return [];
        }

        $preset = is_string($preset) ? $preset : '';

        return $this->ownLooks[$record->key . '|' . $preset] ??= $this->resolveOwnLook($record, $preset === '' ? null : $preset);
    }

    /** @return array<string, mixed> */
    private function resolveOwnLook(Theme $theme, ?string $preset): array
    {
        $definitions = ResolveThemeDefinitionsAction::run();

        return ResolveThemeOwnLookAction::run($definitions[$theme->key] ?? null, $preset, $definitions);
    }

    /**
     * Colours nobody chose change with the preset; chosen ones stay.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function followPreset(array $before, array $after, Get $get, Set $set): void
    {
        foreach (ResolveChosenThemeLookAction::COLOURS as $key => $part) {
            $path = 'meta.editor.' . $part . '.' . $key;
            $colour = $get($path);

            if (blank($colour) || (is_string($colour) && strcasecmp($colour, (string) ($before[$key] ?? '')) === 0)) {
                $set($path, $after[$key] ?? null);
            }
        }
    }

    /** A theme that brings its own controls has no use for the general ones for the page. */
    private function showsPageSettings(Schema $schema): bool
    {
        return $this->schemaRecord($schema) instanceof Theme && $this->controlGroups($schema) === [];
    }

    /** @return array<array-key, ThemeEditorGroupData> */
    private function controlGroups(Schema $schema): array
    {
        $record = $this->schemaRecord($schema);
        $definition = $record instanceof Theme ? $this->themeDefinition($record) : null;

        return $definition instanceof ThemeDefinitionData ? ResolveThemeEditorSchemaAction::run($definition)->groups : [];
    }

    /** @return array<string, string> */
    private function presetOptions(?Model $record): array
    {
        if (! $record instanceof Theme) {
            return ['default' => 'Default'];
        }

        return $this->themeDefinition($record)?->presetOptions() ?: ['default' => 'Default'];
    }

    private function schemaRecord(Schema $schema): ?Model
    {
        $record = $schema->getRecord();

        return $record instanceof Model ? $record : null;
    }

    private function themeDefinition(Theme $theme): ?ThemeDefinitionData
    {
        if (! app()->bound(ThemeRegistry::class)) {
            return null;
        }

        $registry = resolve(ThemeRegistry::class);

        if (! $registry->has($theme->key)) {
            return null;
        }

        return $registry->definition($theme->key);
    }
}
