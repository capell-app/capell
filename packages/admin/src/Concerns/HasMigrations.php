<?php

declare(strict_types=1);

namespace Capell\Admin\Concerns;

use Capell\Core\Enums\Install\InstallMode;

trait HasMigrations
{
    /**
     * @return array<int, string>
     */
    public static function getMigrations(): array
    {
        return InstallMode::withoutHostPermissionMigrations([
            '2026_10_24_000001_create_admin_upload_grants_table',
            '2026_11_04_000001_create_admin_transfer_origins_table',
            '2026_11_13_000001_create_admin_user_invitation_tokens_table',
            '2026_11_13_000002_clear_unused_default_roles',
            '2026_11_14_000001_grant_publish_page_where_update_page_is_granted',
            '2026_11_14_000002_keep_a_new_author_role_without_publish',
            '2026_11_15_000001_create_admin_permission_default_grants_table',
            '2026_11_26_000001_create_admin_login_link_tokens_table',
            '2026_12_08_000001_create_capell_admin_user_preferences_table',
            '2026_12_09_000001_create_capell_admin_report_findings_table',
            '2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted',
            '2026_12_10_000030_move_standalone_roles_to_the_three_default_roles',
            '2026_12_11_000001_create_admin_permission_default_role_grants_table',
            '2026_12_30_000010_index_the_columns_admin_looks_up',
        ]);
    }

    /**
     * @return array<int, string>
     */
    public static function getSettingMigrations(): array
    {
        return [
            '2026_05_10_190834_01_add_admin_settings',
            '2026_05_28_000001_01_add_header_navigation_tree_admin_setting',
            '2026_06_01_000001_01_add_configurator_path_hint_admin_setting',
            '2026_06_05_000001_01_add_report_visibility_admin_setting',
            '2026_08_06_000001_01_add_activity_dashboard_admin_settings',
            '2026_11_30_000001_01_add_page_list_url_admin_setting',
            '2026_12_08_000001_01_add_header_items_admin_setting',
            '2026_12_10_000001_01_delete_single_value_admin_settings',
            '2026_12_25_000001_01_add_check_for_updates_admin_setting',
            '2026_12_29_000001_01_add_how_it_went_closed_admin_setting',
            '2026_12_30_000001_01_add_show_list_charts_admin_setting',
        ];
    }
}
