<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Settings;

use Capell\Admin\Enums\AdminFormActionPositionEnum;
use Capell\Admin\Enums\SidebarCollapseEnum;
use Capell\Admin\Filament\Components\Forms\HtmlEditorSelect;
use Capell\Admin\Filament\Contracts\HasSchema;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AdminSettingsSchema implements HasSchema
{
    public static function make(Schema $schema): array
    {
        return [
            Section::make(__('capell-admin::generic.admin_settings'))
                ->columnSpanFull()
                ->description(__('capell-admin::generic.admin_settings_description'))
                ->schema([
                    Grid::make(2)
                        ->schema([
                            HtmlEditorSelect::make('html_editor')
                                ->helperText(__('capell-admin::form.html_editor_helper')),
                            ToggleButtons::make('sidebar_collapsible')
                                ->label(__('capell-admin::form.sidebar_collapsible'))
                                ->enum(SidebarCollapseEnum::class)
                                ->inline()
                                ->helperText(__('capell-admin::form.sidebar_collapsible_helper')),
                            ToggleButtons::make('form_action_position')
                                ->label(__('capell-admin::form.form_action_position'))
                                ->enum(AdminFormActionPositionEnum::class)
                                ->inline()
                                ->helperText(__('capell-admin::form.form_action_position_helper')),
                            Toggle::make('show_helper_tooltips')
                                ->label(__('capell-admin::form.show_helper_tooltips'))
                                ->helperText(__('capell-admin::form.show_helper_tooltips_helper')),
                            Toggle::make('show_configurator_path_hints')
                                ->label(__('capell-admin::form.show_configurator_path_hints'))
                                ->helperText(__('capell-admin::form.show_configurator_path_hints_helper')),
                        ]),
                ]),
            Section::make(__('capell-admin::generic.interface'))
                ->columnSpanFull()
                ->description(__('capell-admin::generic.admin_interface_description'))
                ->schema([
                    Grid::make(2)
                        ->schema([
                            Toggle::make('hide_info_banner')
                                ->label(__('capell-admin::form.hide_info_banner'))
                                ->helperText(__('capell-admin::form.hide_info_banner_helper')),
                            Toggle::make('enable_import_export')
                                ->label(__('capell-admin::form.enable_import_export'))
                                ->helperText(__('capell-admin::form.enable_import_export_helper')),
                            Toggle::make('show_resource_statistics')
                                ->label(__('capell-admin::form.show_resource_statistics'))
                                ->helperText(__('capell-admin::form.show_resource_statistics_helper')),
                            Toggle::make('show_page_list_urls')
                                ->label(__('capell-admin::form.show_page_list_urls'))
                                ->helperText(__('capell-admin::form.show_page_list_urls_helper')),
                            Toggle::make('enable_activity_timeline')
                                ->label(__('capell-admin::form.enable_activity_timeline'))
                                ->helperText(__('capell-admin::form.enable_activity_timeline_helper')),
                            Toggle::make('enable_header_navigation_tree')
                                ->label(__('capell-admin::form.enable_header_navigation_tree'))
                                ->helperText(__('capell-admin::form.enable_header_navigation_tree_helper')),
                        ]),
                ]),
            Section::make(__('capell-admin::generic.user_resource_bridges'))
                ->columnSpanFull()
                ->description(__('capell-admin::generic.user_resource_bridges_description'))
                ->schema([
                    Grid::make(2)
                        ->schema([
                            Toggle::make('enable_login_audit_user_bridge')
                                ->label(__('capell-admin::form.enable_login_audit_user_bridge'))
                                ->helperText(__('capell-admin::form.enable_login_audit_user_bridge_helper')),
                            Toggle::make('enable_publishing_studio_user_bridge')
                                ->label(__('capell-admin::form.enable_publishing_studio_user_bridge'))
                                ->helperText(__('capell-admin::form.enable_publishing_studio_user_bridge_helper')),
                            Toggle::make('enable_agent_bridge_user_bridge')
                                ->label(__('capell-admin::form.enable_agent_bridge_user_bridge'))
                                ->helperText(__('capell-admin::form.enable_agent_bridge_user_bridge_helper')),
                            Toggle::make('enable_security_access_user_bridge')
                                ->label(__('capell-admin::form.enable_security_access_user_bridge'))
                                ->helperText(__('capell-admin::form.enable_security_access_user_bridge_helper')),
                            Toggle::make('enable_content_ownership_user_bridge')
                                ->label(__('capell-admin::form.enable_content_ownership_user_bridge'))
                                ->helperText(__('capell-admin::form.enable_content_ownership_user_bridge_helper')),
                            Toggle::make('enable_support_actions_user_bridge')
                                ->label(__('capell-admin::form.enable_support_actions_user_bridge'))
                                ->helperText(__('capell-admin::form.enable_support_actions_user_bridge_helper')),
                        ]),
                ]),
        ];
    }
}
