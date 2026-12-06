<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Actions\Pages\PageHasHeroContentWithoutHeroWidgetAction;
use Capell\Admin\Enums\PageHeroAssetSourceEnum;
use Capell\Admin\Enums\PageHeroStyleEnum;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

class SettingsSchema
{
    /**
     * @param  array<int, mixed>  $components
     * @return array<int, mixed>
     */
    public static function make(
        Schema $schema,
        array $components = [],
        string|Closure $pageGroup = 'page',
        ?Closure $modifyParentQueryUsing = null,
        bool $withLayout = true,
        bool $withParent = true,
        bool $withSite = true,
        bool $withType = true,
        bool $withHero = true,
    ): array {
        return [
            NameInput::make('name')
                ->withTitleUpdater(),

            ...($withSite ? [
                SiteSelect::make(),
            ] : []),

            ...($withParent ? [
                self::parentField($schema, $pageGroup, $modifyParentQueryUsing),
            ] : []),

            ...($withType ? [
                self::blueprintField($schema, $pageGroup),
            ] : []),

            ...($withLayout ? [
                LayoutSelect::make('layout_id')
                    ->reactive(),
            ] : []),

            self::orderField(),

            ...($withHero ? [
                self::heroSettingsSection(),
            ] : []),

            ...$components,
        ];
    }

    /**
     * @param  array<int, mixed>  $components
     * @return array<int, mixed>
     */
    public static function pageContext(
        Schema $schema,
        array $components = [],
        string|Closure $pageGroup = 'page',
        ?Closure $modifyParentQueryUsing = null,
        bool $withParent = true,
    ): array {
        return [
            ...($withParent ? [
                self::parentField($schema, $pageGroup, $modifyParentQueryUsing),
            ] : []),

            ...$components,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    public static function pageConfiguration(
        Schema $schema,
        string|Closure $pageGroup = 'page',
        bool $withLayout = true,
        bool $withSite = true,
        bool $withType = true,
    ): array {
        return [
            NameInput::make('name')
                ->withTitleUpdater(),

            ...($withSite ? [
                SiteSelect::make(),
            ] : []),

            ...($withType ? [
                self::blueprintField($schema, $pageGroup),
            ] : []),

            ...($withLayout ? [
                LayoutSelect::make('layout_id')
                    ->reactive(),
            ] : []),

            self::orderField(),
        ];
    }

    public static function templateField(Schema $schema, string|Closure $pageGroup = 'page'): BlueprintSelect
    {
        return self::blueprintField($schema, $pageGroup)
            ->label(__('capell-admin::form.page_template'));
    }

    /**
     * "Add hero" switch for the page editor. New pages start without a hero.
     * A page saved before the switch existed has no stored choice; themes
     * show its hero, so the switch starts on when it has hero text and the
     * page is only changed when someone flips it.
     *
     * @return array<int, mixed>
     */
    public static function heroToggleFields(): array
    {
        return [
            Toggle::make('meta.show_hero')
                ->label(__('capell-admin::form.add_hero'))
                ->default(false)
                ->live()
                ->afterStateHydrated(static function (Toggle $component, ?Model $record): void {
                    if ($record instanceof Pageable && ! self::hasStoredHeroChoice($record)) {
                        $component->state(self::legacyHeroDefault($record));
                    }
                })
                ->dehydrated(static fn (mixed $state, ?Model $record): bool => ! $record instanceof Pageable
                    || self::hasStoredHeroChoice($record)
                    || (bool) $state !== self::legacyHeroDefault($record)),
        ];
    }

    /**
     * Hero presentation options, shown only while the hero is switched on.
     *
     * @return array<int, mixed>
     */
    public static function heroDisplayFields(): array
    {
        $whenHero = static fn (Get $get): bool => (bool) $get('meta.show_hero');

        return [
            Select::make('meta.hero_style')
                ->label(__('capell-admin::form.hero_style'))
                ->options(PageHeroStyleEnum::options())
                ->default('default')
                ->visible($whenHero)
                ->dehydratedWhenHidden(),
            Select::make('meta.hero_asset_source')
                ->label(__('capell-admin::form.hero_asset_source'))
                ->options(PageHeroAssetSourceEnum::options())
                ->default('element')
                ->visible($whenHero)
                ->dehydratedWhenHidden(),
            TextInput::make('meta.hero_height')
                ->label(__('capell-admin::form.hero_height'))
                ->placeholder('min(760px, 92vh)')
                ->maxLength(64)
                ->visible($whenHero)
                ->dehydratedWhenHidden(),
            Checkbox::make('meta.header_over_hero')
                ->label(__('capell-admin::form.header_over_hero'))
                ->visible($whenHero)
                ->dehydratedWhenHidden(),
        ];
    }

    public static function heroSettingsSection(): Section
    {
        return Section::make(__('capell-admin::form.hero_settings'))
            ->compact()
            ->collapsed()
            ->columnSpanFull()
            ->schema(self::heroSettingsFields());
    }

    private static function hasStoredHeroChoice(Model $record): bool
    {
        $meta = $record->getAttribute('meta');

        return is_array($meta) && array_key_exists('show_hero', $meta);
    }

    private static function legacyHeroDefault(Model $record): bool
    {
        if ($record instanceof Page) {
            return PageHasHeroContentWithoutHeroWidgetAction::run($record);
        }

        return false;
    }

    /**
     * @return array<int, mixed>
     */
    private static function heroSettingsFields(): array
    {
        return [
            Checkbox::make('meta.show_hero')
                ->label(__('capell-admin::form.show_hero'))
                ->helperText(__('capell-admin::form.show_hero_helper'))
                ->default(true),
            Checkbox::make('meta.header_over_hero')
                ->label(__('capell-admin::form.header_over_hero'))
                ->helperText(__('capell-admin::form.page_header_over_hero_helper')),
            Select::make('meta.hero_style')
                ->label(__('capell-admin::form.hero_style'))
                ->helperText(__('capell-admin::form.hero_style_helper'))
                ->options(PageHeroStyleEnum::options())
                ->default('default'),
            TextInput::make('meta.hero_height')
                ->label(__('capell-admin::form.hero_height'))
                ->helperText(__('capell-admin::form.hero_height_helper'))
                ->placeholder('min(760px, 92vh)')
                ->maxLength(64),
            Select::make('meta.hero_asset_source')
                ->label(__('capell-admin::form.hero_asset_source'))
                ->helperText(__('capell-admin::form.hero_asset_source_helper'))
                ->options(PageHeroAssetSourceEnum::options())
                ->default('element'),
        ];
    }

    private static function parentField(
        Schema $schema,
        string|Closure $pageGroup = 'page',
        ?Closure $modifyParentQueryUsing = null,
    ): ParentSelect {
        return ParentSelect::make('parent_id')
            ->label(__('capell-admin::form.parent_page'))
            ->reactive()
            ->withHintEditAction()
            ->setupRelation('parent', $schema)
            ->pageGroup($modifyParentQueryUsing instanceof Closure ? $modifyParentQueryUsing : $pageGroup);
    }

    private static function blueprintField(Schema $schema, string|Closure $pageGroup = 'page'): BlueprintSelect
    {
        return BlueprintSelect::make('blueprint_id')
            ->label(__('capell-admin::form.page_type'))
            ->pageGroup($pageGroup)
            ->withRelation()
            ->withSystemTypes(function (?Pageable $record, Get $get): bool {
                if ($record instanceof Pageable && $record->blueprint?->isSystem() === true) {
                    return true;
                }

                return (bool) $get('with_system_types');
            })
            ->when(
                $schema->isCreating(),
                fn (BlueprintSelect $component): BlueprintSelect => $component->withCreateForm(),
                fn (BlueprintSelect $component): BlueprintSelect => $component->withEditForm(),
            );
    }

    private static function orderField(): TextInput
    {
        return TextInput::make('order')
            ->label(__('capell-admin::form.order'))
            ->numeric()
            ->minValue(0)
            ->step(1);
    }
}
