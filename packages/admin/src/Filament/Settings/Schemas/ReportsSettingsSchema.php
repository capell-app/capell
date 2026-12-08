<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Settings\Schemas;

use Capell\Admin\Actions\Reports\BuildReportVisibilityFormStateAction;
use Capell\Admin\Filament\Contracts\HasSchema;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

final class ReportsSettingsSchema implements HasSchema
{
    /**
     * One row per report and one column per role, so who sees what reads at a glance.
     *
     * @return list<Component>
     */
    public static function make(Schema $schema): array
    {
        $roles = BuildReportVisibilityFormStateAction::roles();

        return [
            Section::make(__('capell-admin::reports.settings_heading'))
                ->columnSpanFull()
                ->description(__('capell-admin::reports.settings_description'))
                ->schema([
                    Repeater::make('report_visibility')
                        ->hiddenLabel()
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false)
                        ->defaultItems(0)
                        ->table([
                            TableColumn::make(__('capell-admin::reports.report')),
                            ...array_map(
                                fn (array $role): TableColumn => TableColumn::make($role['label'])->alignCenter(),
                                $roles,
                            ),
                        ])
                        ->schema([
                            Hidden::make('report_key')
                                ->dehydrated(),
                            TextEntry::make('report_name')
                                ->hiddenLabel()
                                ->state(fn (Get $get): string => (string) $get('report_label'))
                                ->belowContent(fn (Get $get): ?string => is_string($get('report_description')) && $get('report_description') !== ''
                                    ? $get('report_description')
                                    : null),
                            ...array_map(
                                fn (int $index, array $role): Checkbox => Checkbox::make('roles.' . $index)
                                    ->label($role['label'])
                                    ->hiddenLabel(),
                                array_keys($roles),
                                $roles,
                            ),
                        ]),
                ]),
        ];
    }
}
