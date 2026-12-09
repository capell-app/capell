<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\BlockTemplates;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Actions\EditAction;
use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Admin\Filament\Resources\BlockTemplates\Pages\ManageBlockTemplates;
use Capell\Core\Models\BlockTemplate;
use Capell\Core\Support\Json\JsonCodec;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Override;

final class BlockTemplateResource extends Resource
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquaresPlus;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::SquaresPlus;

    protected static ?int $navigationSort = 45;

    // Reached from the Blueprints list header, so it does not take its own sidebar item.
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return class-string<BlockTemplate>
     */
    #[Override]
    public static function getModel(): string
    {
        return BlockTemplate::class;
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.block_templates');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Design;
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.block_template');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.block_templates');
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('capell-admin::form.block_template_details'))
                    ->schema([
                        TextInput::make('name')
                            ->label(__('capell-admin::form.name'))
                            ->required()
                            ->maxLength(255),
                        Textarea::make('description')
                            ->label(__('capell-admin::form.description')),
                        Toggle::make('enabled')
                            ->label(__('capell-admin::form.enabled'))
                            ->default(true),
                    ]),
                CodeEditor::make('blocks')
                    ->label(__('capell-admin::form.block_template_blocks'))
                    ->required()
                    ->formatStateUsing(fn (mixed $state): string => self::formatBlocksState($state))
                    ->dehydrateStateUsing(fn (mixed $state): array => self::decodeBlocksState($state))
                    ->rules(['json'])
                    ->columnSpanFull(),
            ]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('capell-admin::table.name'))
                    ->searchable()
                    ->sortable(),
                IconColumn::make('enabled')
                    ->label(__('capell-admin::form.enabled'))
                    ->boolean()
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label(__('capell-admin::table.updated_at'))
                    ->since()
                    ->dateTimeTooltip()
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            // A search that matches nothing is not a first run, and only someone who can create a template is told to.
            ->emptyStateHeading(fn (HasTable $livewire): string => (string) ($livewire->hasTableSearch()
                ? __('capell-admin::generic.no_block_templates_match')
                : __('capell-admin::generic.no_block_templates')))
            ->emptyStateDescription(fn (HasTable $livewire): string => (string) match (true) {
                $livewire->hasTableSearch() => __('capell-admin::generic.no_block_templates_match_description'),
                self::canCreate() => __('capell-admin::generic.no_block_templates_description'),
                default => __('capell-admin::generic.no_block_templates_description_read_only'),
            })
            ->emptyStateIcon('heroicon-o-squares-2x2')
            ->defaultSort('name');
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ManageBlockTemplates::route('/'),
        ];
    }

    /**
     * Editors never type the key: it is the name in lower case with underscores, made unique with a number.
     */
    public static function uniqueKeyFor(string $name): string
    {
        // Cut short of the 255 character column so a suffix still fits.
        $base = mb_substr(Str::slug($name, '_'), 0, 240);
        $base = $base === '' ? 'block_template' : $base;

        $key = $base;
        $suffix = 2;

        // A stored template with a built-in key would replace that built-in in the Insert list.
        while (in_array($key, ContentBuilder::DEFAULT_TEMPLATE_KEYS, true) || BlockTemplate::query()->where('key', $key)->exists()) {
            $key = $base . '_' . $suffix++;
        }

        return $key;
    }

    private static function formatBlocksState(mixed $state): string
    {
        if (is_string($state)) {
            return $state;
        }

        if (! is_array($state) || $state === []) {
            $state = [
                ['type' => 'content', 'data' => ['content' => '']],
            ];
        }

        return JsonCodec::encode($state, JSON_PRETTY_PRINT);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function decodeBlocksState(mixed $state): array
    {
        if (is_array($state)) {
            return $state;
        }

        if (! is_string($state) || Str::trim($state) === '') {
            return [];
        }

        return array_values(JsonCodec::decodeArray($state));
    }
}
