<?php

declare(strict_types=1);

namespace TrackingPlatform\Web;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Shared\View\View;

final class BrowserErrorCatalog
{
    private function __construct() {}

    public static function message(View $view, string $reason): string
    {
        return match ($reason) {
            'unauthorized', 'login_required' => $view->text('errors.your_sign_in_is_no_longer_valid_please_sign_in'),
            'forbidden', 'owner_forbidden' => $view->text('errors.you_do_not_have_permission_for_this_action'),
            'account_suspended' => $view->text('errors.the_account_is_temporarily_suspended_please_try_again_later'),
            'csrf', 'csrf_failed' => $view->text('errors.the_security_check_failed_reload_the_page_and_try_again'),
            'setup_required' => $view->text('errors.setup_is_not_complete_yet_start_the_setup_first'),
            'setup_locked' => $view->text('errors.installation_is_already_complete_and_setup_is_locked'),
            'maintenance' => $view->text('errors.the_platform_requires_an_update_operators_can_run_it_from'),
            'method_not_allowed' => $view->text('errors.this_action_is_not_available_for_this_request'),
            'not_found' => $view->text('errors.the_requested_page_was_not_found'),
            'invalid_route' => $view->text('errors.the_requested_address_is_invalid'),
            'request_too_large' => $view->text('errors.the_request_is_too_large'),
            'rate_limited' => $view->text('errors.too_many_requests_wait_briefly_and_try_again'),
            'unsupported_media_type' => $view->text('errors.the_submitted_data_format_is_not_supported'),
            'unreadable_request' => $view->text('errors.the_request_could_not_be_read_please_try_again'),
            'invalid_form', 'invalid_request', 'operation_mode_invalid', 'track_configuration_invalid' => $view->text('errors.the_form_data_is_invalid_please_check_the_entries'),

            'setup_database_access_denied' => $view->text('errors.database_access_was_denied_check_the_database_name_username_and'),
            'setup_database_missing' => $view->text('errors.the_selected_database_was_not_found_create_it_or_check'),
            'setup_database_connection' => $view->text('errors.the_database_cannot_be_reached_check_the_database_server_and'),
            'setup_database_ddl' => $view->text('errors.the_database_schema_could_not_be_created_or_changed_check'),
            'setup_storage' => $view->text('errors.the_required_server_directories_are_not_writable_check_permissions_for'),
            'setup_configuration' => $view->text('errors.the_configuration_could_not_be_safely_saved_or_read_check'),
            'setup_migration' => $view->text('errors.database_setup_could_not_be_completed_check_the_migration_state'),
            'setup_failed' => $view->text('errors.an_internal_server_error_interrupted_setup_please_try_again_later'),
            'setup_busy' => $view->text('errors.another_setup_request_is_running_wait_briefly_and_try_again'),
            'setup_database_in_use' => $view->text('errors.this_database_already_contains_another_account_use_an_empty_database'),
            'invalid_configuration' => $view->text('errors.the_configuration_is_invalid_check_the_base_url_environment_language'),
            'invalid_operator' => $view->text('errors.the_operator_details_are_invalid_check_the_email_address_password'),
            'setup_config_base_url' => $view->text('errors.the_base_url_is_invalid_enter_the_http_or_https'),
            'setup_config_environment' => $view->text('errors.the_environment_is_invalid_choose_production_or_local_development'),
            'setup_config_locale' => $view->text('errors.the_language_is_invalid_choose_german_or_english'),
            'setup_config_database_host' => $view->text('errors.the_database_server_is_invalid_check_the_host_name'),
            'setup_config_database_port' => $view->text('errors.the_database_port_is_invalid_enter_a_port_number_between'),
            'setup_config_database_name' => $view->text('errors.the_database_name_is_invalid_check_the_name_of_the'),
            'setup_config_database_user' => $view->text('errors.the_database_user_is_invalid_check_the_username'),
            'setup_config_database_prefix' => $view->text('errors.the_table_prefix_is_invalid_use_1_to_16_lowercase'),
            'setup_config_mail_address' => $view->text('errors.the_sender_address_is_invalid_enter_a_valid_email_address'),
            'setup_operator_email' => $view->text('errors.the_operator_email_address_is_invalid'),
            'setup_operator_password' => $view->text('errors.the_operator_password_must_contain_12_to_1024_characters'),
            'setup_operator_password_confirmation' => $view->text('errors.the_two_operator_passwords_do_not_match'),
            'setup_legal_consent' => $view->text('auth.please_accept_both_legal_documents'),
            'setup_legal_version' => $view->text('auth.please_accept_the_currently_published_legal_documents'),

            'device_not_found' => $view->text('errors.the_device_was_not_found_or_you_do_not_have'),
            'device_limit' => $view->text('errors.this_account_has_reached_its_device_limit'),
            'device_name' => $view->text('errors.please_enter_a_valid_device_name_with_at_most_255'),
            'device_description' => $view->text('errors.the_device_description_is_invalid_or_longer_than_65_535'),
            'device_field', 'device_date' => $view->text('errors.the_device_data_could_not_be_read_from_the_server'),
            'device_create' => $view->text('errors.the_device_could_not_be_created_by_the_server_check'),
            'device_update' => $view->text('errors.the_device_could_not_be_saved_by_the_server_please'),
            'owner_not_found' => $view->text('errors.the_selected_owner_account_was_not_found'),
            'owner_inactive', 'target_inactive' => $view->text('errors.the_selected_account_is_not_active'),
            'invalid_token' => $view->text('errors.the_device_token_is_invalid_or_has_already_been_used'),
            'token_already_registered' => $view->text('errors.this_device_token_is_already_assigned_to_a_device'),
            'token_not_active' => $view->text('errors.the_device_token_is_no_longer_active'),
            'token_import' => $view->text('errors.the_server_could_not_complete_the_token_import_please_try'),
            'reauthentication_required' => $view->text('errors.confirm_this_action_with_your_current_password'),

            'device_type_not_found' => $view->text('errors.the_device_type_was_not_found_or_you_do_not'),
            'device_type_not_owned' => $view->text('errors.the_device_type_does_not_belong_to_the_selected_account'),
            'device_type_in_use' => $view->text('errors.the_device_type_is_still_assigned_to_a_device'),
            'device_type_name' => $view->text('errors.please_enter_a_valid_device_type_name_with_at_most'),
            'device_type_description' => $view->text('errors.the_device_type_description_is_invalid_or_longer_than_65'),
            'device_type_field', 'device_type_date' => $view->text('errors.the_device_type_data_could_not_be_read_from_the'),
            'device_type_create' => $view->text('errors.the_device_type_could_not_be_created_by_the_server'),
            'device_type_update' => $view->text('errors.the_device_type_could_not_be_saved_by_the_server'),

            'grantee_not_found' => $view->text('errors.the_recipient_account_was_not_found'),
            'grantee_inactive' => $view->text('errors.the_recipient_account_is_not_active'),
            'grant_values', 'grant_scope' => $view->text('errors.the_sharing_details_are_invalid_check_the_recipient_permission_and'),
            'grant_changed' => $view->text('errors.the_share_was_changed_meanwhile_reload_the_page'),
            'grant_exists' => $view->text('errors.an_active_share_already_exists_for_this_recipient_and_scope'),
            'grant_not_active' => $view->text('errors.the_share_is_no_longer_active'),
            'share_not_active' => $view->text('errors.the_public_share_is_no_longer_active'),
            'share_not_found' => $view->text('errors.the_share_was_not_found'),
            'share_name' => $view->text('errors.please_enter_a_valid_name_for_the_share_with_at'),
            'share_unavailable' => $view->text('errors.this_public_share_is_unavailable'),
            'sharing_field', 'sharing_date' => $view->text('errors.the_sharing_data_could_not_be_read_from_the_server'),
            'invalid_number', 'integer_range', 'number_range' => $view->text('errors.please_enter_a_whole_number_within_the_allowed_range'),
            'grant_create', 'share_create' => $view->text('errors.the_share_could_not_be_saved_by_the_server_check'),

            'user_not_found' => $view->text('errors.the_user_was_not_found'),
            'target_not_operator' => $view->text('errors.the_account_does_not_have_this_operator_role'),
            'last_operator' => $view->text('errors.the_last_active_operator_cannot_be_removed'),
            'role_changed' => $view->text('errors.the_operator_role_was_changed_meanwhile_reload_the_page'),
            'operator_count', 'operator_lock', 'user_list' => $view->text('errors.user_administration_could_not_be_loaded_please_try_again_later'),
            'operator_action' => $view->text('errors.the_user_action_could_not_be_completed_by_the_server'),
            'user_create' => $view->text('errors.the_user_could_not_be_created_by_the_server_check'),

            'apn_upload' => $view->text('errors.apn_upload'),
            'apn_filename' => $view->text('errors.apn_filename'),
            'apn_notes' => $view->text('errors.apn_notes'),
            'apn_duplicate' => $view->text('errors.apn_duplicate'),
            'apn_status' => $view->text('errors.apn_status'),
            'apn_unavailable' => $view->text('errors.apn_unavailable'),
            'apn_report' => $view->text('errors.apn_report'),
            'apn_field' => $view->text('errors.apn_field'),
            'apn_release_create' => $view->text('errors.apn_release_create'),
            'apn_assignment_create' => $view->text('errors.apn_assignment_create'),
            'apn_package_incompatible' => $view->text('errors.apn_package_incompatible'),
            'apn_package_transport' => $view->text('errors.apn_package_transport'),
            'apn_package_header' => $view->text('errors.apn_package_header'),
            'apn_package_size' => $view->text('errors.apn_package_size'),
            'apn_package_manifest' => $view->text('errors.apn_package_manifest'),
            'apn_package_layout' => $view->text('errors.apn_package_layout'),
            'apn_package_hash_mismatch' => $view->text('errors.apn_package_hash_mismatch'),
            'apn_package_container_hash_mismatch' => $view->text('errors.apn_package_container_hash_mismatch'),
            'apn_package_fingerprint_mismatch' => $view->text('errors.apn_package_fingerprint_mismatch'),
            'apn_download_unavailable' => $view->text('errors.apn_download_unavailable'),
            'apn_download_failed' => $view->text('errors.apn_download_failed'),
            'upload' => $view->text('errors.the_firmware_file_could_not_be_read_select_a_valid'),
            'invalid_factory_partition_table' => $view->text('errors.invalid_factory_partition_table'),
            'invalid_package_header' => $view->text('errors.the_file_is_not_a_valid_gtfw_firmware_package'),
            'invalid_payload_size' => $view->text('errors.the_firmware_package_contains_an_invalid_payload_size'),
            'invalid_manifest' => $view->text('errors.the_firmware_package_manifest_is_invalid_or_incomplete'),
            'hash_mismatch' => $view->text('errors.the_firmware_checksum_does_not_match_the_manifest'),
            'filename' => $view->text('errors.the_firmware_filename_is_invalid'),
            'firmware_version_length' => $view->text('errors.the_firmware_version_must_contain_at_most_64_characters'),
            'build_reference' => $view->text('errors.the_build_reference_is_invalid_or_longer_than_255_characters'),
            'release_notes' => $view->text('errors.the_release_notes_are_invalid_or_longer_than_65_535'),
            'release_duplicate' => $view->text('errors.this_firmware_version_already_exists_for_this_board_and_revision'),
            'release_status' => $view->text('errors.the_requested_firmware_status_is_invalid'),
            'release_unavailable' => $view->text('errors.this_firmware_release_is_unavailable'),
            'release_not_found' => $view->text('errors.the_firmware_release_was_not_found'),
            'release_list' => $view->text('errors.the_firmware_catalog_could_not_be_loaded'),
            'board_mismatch' => $view->text('errors.the_firmware_is_not_intended_for_this_device_board'),
            'board_revision_mismatch' => $view->text('errors.the_firmware_is_not_intended_for_this_device_board_revision'),
            'update_policy' => $view->text('errors.the_update_option_is_invalid_or_unavailable_for_this_device'),
            'hardware_report' => $view->text('errors.the_hardware_report_could_not_be_processed'),
            'firmware_field', 'firmware_date' => $view->text('errors.the_firmware_data_could_not_be_read_from_the_server'),
            'release_create', 'assignment_create' => $view->text('errors.the_firmware_update_could_not_be_saved_by_the_server'),
            'download_unavailable' => $view->text('errors.the_firmware_download_is_unavailable_for_this_assignment'),
            'download_failed' => $view->text('errors.the_firmware_file_could_not_be_read_or_verified_on'),

            'track_not_found' => $view->text('errors.the_track_was_not_found'),
            'time_range' => $view->text('errors.the_time_range_is_invalid_check_the_start_and_end'),
            'history_bounds', 'history_target' => $view->text('errors.the_requested_map_range_is_invalid'),
            'history_range_too_large' => $view->text('errors.the_selected_range_contains_too_many_position_points_choose_a'),
            'history_offset_not_supported' => $view->text('errors.this_map_query_does_not_support_a_history_offset'),
            'history_count', 'history_snapshot', 'history_reduction' => $view->text('errors.the_position_history_could_not_be_loaded_or_prepared'),
            'position_id' => $view->text('errors.the_selected_position_was_not_found'),
            'position_field', 'position_date' => $view->text('errors.the_position_data_could_not_be_read_from_the_server'),
            'invalid_json', 'invalid_positions_batch' => $view->text('errors.the_position_data_has_an_invalid_format'),
            'revision_conflict' => $view->text('errors.the_track_was_changed_meanwhile_reload_the_page_and_repeat'),
            'last_track_protected' => $view->text('errors.the_last_track_cannot_be_deleted_because_it_accepts_new_positions'),
            'adjustment_removed', 'adjustment_removed_visible' => $view->text('errors.this_track_action_is_no_longer_supported'),
            'merge_tracks' => $view->text('errors.the_tracks_could_not_be_merged_check_the_selection'),
            'adjustment_input_incomplete' => $view->text('tracking.adjustment_input_incomplete'),
            'split_position' => $view->text('errors.the_track_could_not_be_split_at_this_position'),
            'adjustment', 'adjustment_transaction', 'track_boundary_order', 'track_position' => $view->text('errors.the_track_adjustment_is_invalid_check_the_position_order_and'),
            'track_update', 'track_merge', 'track_split' => $view->text('errors.the_server_could_not_read_the_adjusted_track_from_the'),
            'adjustment_state', 'track_field', 'track_date' => $view->text('errors.the_track_data_could_not_be_read_from_the_server'),
            'track_pagination' => $view->text('errors.the_requested_track_page_is_invalid'),
            'recompute_range' => $view->text('errors.the_recomputation_range_is_invalid'),
            'recompute_confirmation_points' => $view->text('errors.movement_confirmation_requires_at_least_two_consecutive_confirmation_points'),
            'recompute_batch_size', 'recompute_configuration', 'recompute_event', 'recompute_state' => $view->text('errors.recomputation_could_not_be_prepared'),

            'invalid_telemetry_settings' => $view->text('errors.the_telemetry_settings_are_invalid_check_the_module_and_values'),
            'duplicate_module_key' => $view->text('errors.a_telemetry_module_was_specified_more_than_once'),
            'module_not_found' => $view->text('errors.the_telemetry_module_was_not_found'),
            'module_directory' => $view->text('errors.the_telemetry_module_directory_could_not_be_read'),
            'telemetry_field', 'telemetry_date' => $view->text('errors.the_telemetry_data_could_not_be_read_from_the_server'),
            'hardware_field', 'hardware_date' => $view->text('errors.the_hardware_data_could_not_be_read_from_the_server'),
            'activity_not_found' => $view->text('errors.the_activity_was_not_found'),
            'activity_pagination', 'activity_position_pagination' => $view->text('errors.the_requested_activity_page_is_invalid'),
            'activity_status' => $view->text('errors.the_activity_status_in_the_server_state_is_invalid'),
            'activity_date', 'activity_field', 'activity_position_field' => $view->text('errors.the_activity_data_could_not_be_read_from_the_server'),

            'confirmation_required' => $view->text('common.explicitly_confirm_the_database_update'),
            'migration_state_invalid' => $view->text('common.the_migration_state_cannot_be_read_safely_nothing_was_executed'),
            'migration_apply_failed' => $view->text('errors.the_database_update_could_not_be_completed'),
            'invalid_action' => $view->text('errors.the_requested_action_is_invalid'),
            'command_not_found' => $view->text('errors.the_device_command_was_not_found'),
            'command_open' => $view->text('errors.there_is_already_an_open_command_for_this_device'),
            'command_rate_limit' => $view->text('errors.too_many_device_commands_were_requested_please_wait_briefly'),
            'command_field', 'command_date' => $view->text('errors.the_command_data_could_not_be_read_from_the_server'),
            'command_create', 'result_store' => $view->text('errors.the_device_command_could_not_be_saved_by_the_server'),
            'result_conflict' => $view->text('errors.a_different_result_is_already_stored_for_this_device_command'),
            'result_validation', 'invalid_update_result' => $view->text('errors.the_device_command_result_does_not_match_the_expected_format'),

            default => $view->text('errors.the_action_could_not_be_completed_please_try_again_later'),
        };
    }

    public static function serverFailure(View $view, string $reference): string
    {
        return $view->text(
            'errors.server_failure',
            ['reference' => $reference],
        );
    }

    public static function databaseFailure(View $view, string $reason, string $reference): string
    {
        if (!in_array($reason, ['database_access_denied', 'database_missing', 'database_connection'], true)) {
            return self::serverFailure($view, $reference);
        }
        $message = match ($reason) {
            'database_access_denied' => $view->text('errors.access_to_the_database_was_denied_check_the_database_user'),
            'database_missing' => $view->text('errors.the_configured_database_was_not_found_check_the_database_name'),
            'database_connection' => $view->text('errors.the_database_could_not_be_reached_check_the_server_and'),
        };

        return $message . ' ' . $view->text('errors.reference') . $reference;
    }
}
