<?php

declare(strict_types=1);

namespace Capell\Core\Concerns;

use Capell\Core\Enums\Install\InstallMode;

trait HasMigrations
{
    /**
     * @return list<string>
     */
    public static function getMigrations(): array
    {
        return InstallMode::withoutHostPermissionMigrations([
            '2026_05_10_190832_02_create_languages_table',
            '2026_05_10_190832_03_create_blueprints_table',
            '2026_05_10_190832_04_create_themes_table',
            '2026_05_10_190832_05_create_sites_table',
            '2026_05_10_190832_06_create_site_domains_table',
            '2026_05_10_190832_07_create_translations_table',
            '2026_05_10_190832_08_create_layouts_table',
            '2026_05_10_190832_12_create_pages_table',
            '2026_05_10_190832_13_create_page_urls_table',
            '2026_05_10_190832_14_create_redirect_health_snapshots_table',
            '2026_05_10_190832_15_create_asset_attachments_table',
            '2026_05_10_190832_16_create_content_graph_edges_table',
            '2026_05_10_190832_17_add_collection_index_to_media_table',
            '2026_05_10_190832_18_add_bio_to_users_table',
            '2026_05_10_190832_19_add_team_id_to_permission_tables',
            '2026_05_10_190832_20_create_page_role_restrictions_table',
            '2026_05_10_190832_21_add_dismissed_hints_to_users_table',
            '2026_05_10_190832_22_add_preferred_admin_language_to_users_table',
            '2026_05_10_190832_23_create_capell_upgrade_log_table',
            '2026_05_10_190832_24_create_capell_extensions_table',
            '2026_05_10_190832_26_create_capell_marketplace_installs_table',
            '2026_05_10_190832_27_create_capell_extension_health_alerts_table',
            '2026_05_10_190832_28_create_capell_admin_notification_subscriptions_table',
            '2026_05_26_000001_create_capell_upgrade_runs_table',
            '2026_05_26_000002_create_capell_upgrade_run_events_table',
            '2026_05_29_000001_create_deletion_batches_table',
            '2026_05_31_000001_create_content_locks_table',
            '2026_06_13_000001_create_capell_public_render_contract_events_table',
            '2026_06_24_000001_change_pages_visible_columns_to_datetime',
            '2026_06_25_000001_add_deleted_at_to_media_table',
            '2026_06_25_000002_add_deleted_at_to_translations_table',
            '2026_06_25_000004_create_layout_content_snapshots_table',
            '2026_06_25_000005_create_blueprint_schema_snapshots_table',
            '2026_06_25_000006_create_block_templates_table',
            '2026_06_25_000007_add_content_structure_override_to_pages_table',
            '2026_06_26_000001_create_stored_events_table',
            '2026_06_26_000002_create_snapshots_table',
            '2026_06_26_000003_create_page_workflow_states_table',
            '2026_06_26_000004_create_page_revisions_table',
            '2026_06_26_000005_drop_legacy_page_content_snapshots_table',
            '2026_07_22_000001_create_metric_collection_runs_table',
            '2026_07_22_000002_create_metric_daily_rollups_table',
            '2026_07_22_000003_create_metric_events_table',
            '2026_07_23_000001_create_capell_upgrade_locks_table',
            '2026_07_23_000002_enforce_global_permission_team_uniqueness',
            '2026_08_02_000001_add_asset_lookup_index_to_asset_attachments',
            '2026_08_05_000001_add_auto_update_policy_to_capell_extensions',
            '2026_08_06_000001_add_uuid_to_sites_table',
            '2026_08_06_000002_create_activity_buckets_table',
            '2026_08_09_000001_add_port_to_site_domains_table',
            '2026_08_09_000002_enforce_active_site_domain_origin_uniqueness',
            '2026_08_13_000001_create_editor_scratch_drafts_table',
            '2026_10_29_000002_add_revision_to_editor_scratch_drafts_table',
            '2026_08_13_000002_add_admin_workspace_preferences_to_users_table',
            '2026_08_14_000001_add_provider_recovery_to_capell_extensions',
            '2026_08_18_000001_create_activity_visitors_table',
            '2026_09_04_000001_create_property_sets_table',
            '2026_09_04_000002_create_property_definitions_table',
            '2026_09_04_000003_create_blueprint_property_sets_table',
            '2026_09_04_000004_create_taxonomies_table',
            '2026_09_04_000005_create_terms_table',
            '2026_09_04_000006_create_page_term_table',
            '2026_09_04_000007_create_page_property_values_table',
            '2026_09_04_000008_create_term_property_values_table',
            '2026_09_04_000009_sync_builtin_property_sets',
            '2026_09_26_000001_create_reporting_incidents_table',
            '2026_09_29_000001_remove_implicit_timestamp_updates',
            '2026_10_05_000001_add_attribute_changes_to_activity_log_table',
            '2026_10_24_000001_create_site_domain_claim_locks_table',
            '2026_10_29_000001_repair_admin_workspace_preferences_on_users_table',
            '2026_10_29_000002_repair_ancillary_user_columns',
            '2026_11_02_000001_create_capell_security_weakness_findings_table',
            '2026_11_02_000002_create_capell_security_remediation_approvals_table',
            '2026_11_02_000003_create_capell_security_remediation_runs_table',
            '2026_11_03_000001_create_public_read_eligibility_state_table',
            '2026_11_03_000004_create_public_read_owed_withdrawals_table',
            '2026_11_03_000005_create_public_read_projection_watermarks_table',
            '2026_11_03_000001_harden_security_scan_lifecycle',
            '2026_11_03_000001_add_node_columns_to_capell_security_remediation_runs_table',
            '2026_11_03_000001_create_capell_extension_quarantines_table',
            '2026_11_08_000001_add_source_to_page_revisions_table',
            '2026_11_11_000001_add_standalone_visibility_indexes_to_pages_table',
            '2026_11_11_000002_add_constraints_to_property_definitions_table',
            '2026_11_11_000002_add_fallback_language_id_to_languages_table',
            '2026_11_11_000010_add_media_foreign_key_to_property_values_tables',
            '2026_11_11_000011_add_media_id_index_to_property_values_tables',
            '2026_11_12_000001_create_capell_inbound_webhook_events_table',
            '2026_11_14_000001_share_translation_media_with_translatable_owner',
            '2026_11_14_000010_create_capell_ai_provenance_table',
            '2026_11_15_000001_add_source_fingerprints_to_translations_table',
            '2026_11_15_000010_create_capell_idempotency_keys_table',
            '2026_11_15_000020_add_claim_tokens_to_capell_idempotency_keys_table',
            '2026_11_19_000010_create_capell_host_load_rollups_table',
            '2026_11_22_000010_store_asset_attachment_keys_as_text',
            '2026_11_29_000010_create_activity_source_days_table',
            '2026_11_29_000020_create_activity_subject_days_table',
            '2026_11_29_000030_add_collection_started_at_to_metric_collection_runs_table',
            '2026_12_02_000010_add_first_sign_in_columns_to_users_table',
            '2026_12_08_000010_create_capell_role_assignments_table',
            '2026_12_08_000020_add_last_signed_in_at_to_users_table',
            '2026_12_08_000040_create_redirect_hit_days_table',
            '2026_12_09_000010_enforce_one_default_language',
            '2026_12_10_000010_add_show_developer_tools_to_users_table',
            '2026_12_10_000020_move_people_to_the_three_default_roles',
            '2026_12_16_000010_add_embedded_install_tables_and_user_columns',
            '2026_12_19_000010_clear_saved_page_editing_modes',
            '2026_12_21_000010_drop_stale_permission_pivot_primary_keys',
            '2026_12_23_000010_store_short_text_without_padding_on_postgresql',
            '2026_12_24_000010_create_page_drafts_table',
            '2026_12_25_000010_let_the_footer_line_follow_the_business_name',
            '2026_12_26_000010_let_page_drafts_go_live_at_a_date',
            '2026_12_29_000010_create_capell_slow_page_days_table',
        ]);
    }

    /**
     * @return list<string>
     */
    public static function getSettingMigrations(): array
    {
        return [
            '2026_05_10_190833_01_add_locale_settings',
            '2026_05_10_190833_02_create_theme_studio_settings',
            '2026_05_23_180001_add_image_source_settings',
        ];
    }
}
