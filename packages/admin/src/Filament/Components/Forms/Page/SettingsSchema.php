<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Core\Contracts\Pageable;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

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
        bool $withOrder = true,
    ): array {
        return [
            self::nameField(),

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

            ...($withOrder ? [self::orderField()] : []),

            ...$components,
        ];
    }

    public static function nameField(): NameInput
    {
        return NameInput::make('name')
            ->withTitleUpdater();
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

    public static function orderField(): TextInput
    {
        return TextInput::make('order')
            ->label(__('capell-admin::form.order'))
            ->numeric()
            ->minValue(0)
            // The most every supported database keeps in this column.
            ->maxValue(2147483647)
            ->step(1);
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
}
