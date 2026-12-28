<?php
http_response_code(404);
exit;
__halt_compiler();
CREATE TABLE IF NOT EXISTS `{{table_prefix}}rate_limit_buckets` (
  `bucket_class` varchar(64) NOT NULL,
  `scope_hash` binary(32) NOT NULL,
  `token_balance` decimal(20,6) NOT NULL,
  `capacity` decimal(20,6) NOT NULL,
  `refill_per_second` decimal(20,6) NOT NULL,
  `last_refilled_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`bucket_class`,`scope_hash`),
  CONSTRAINT `chk_rate_limit_buckets_balance` CHECK (`token_balance` >= 0 and `token_balance` <= `capacity`),
  CONSTRAINT `chk_rate_limit_buckets_capacity` CHECK (`capacity` > 0),
  CONSTRAINT `chk_rate_limit_buckets_refill` CHECK (`refill_per_second` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}rate_limit_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `bucket_class` varchar(64) NOT NULL,
  `scope_hash` binary(32) NOT NULL,
  `occurred_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rate_limit_events_scope_time` (`bucket_class`,`scope_hash`,`occurred_at`,`id`),
  CONSTRAINT `{{table_prefix}}fk_rate_limit_events_bucket` FOREIGN KEY (`bucket_class`, `scope_hash`) REFERENCES `{{table_prefix}}rate_limit_buckets` (`bucket_class`, `scope_hash`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `email` varchar(320) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `status` varchar(32) NOT NULL,
  `email_verified_at` datetime(3) DEFAULT NULL,
  `login_failed_count` int(10) unsigned NOT NULL DEFAULT 0,
  `login_failed_window_at` datetime(3) DEFAULT NULL,
  `login_locked_until` datetime(3) DEFAULT NULL,
  `password_changed_at` datetime(3) DEFAULT NULL,
  `preferred_locale` char(2) NOT NULL DEFAULT 'de',
  `suspended_at` datetime(3) DEFAULT NULL,
  `suspended_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `suspension_reason` varchar(255) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_public_id` (`public_id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_status` (`status`),
  KEY `{{table_prefix}}fk_users_suspended_by` (`suspended_by_user_id`),
  CONSTRAINT `{{table_prefix}}fk_users_suspended_by` FOREIGN KEY (`suspended_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_users_status` CHECK (`status` in ('pending_verification','active','suspended','deleting')),
  CONSTRAINT `chk_users_locale` CHECK (`preferred_locale` in ('de','en'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}apn_data_releases` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL,
  `logic_sha256` binary(32) NOT NULL,
  `provider_schema` bigint(20) unsigned NOT NULL,
  `apn_version` bigint(20) unsigned NOT NULL,
  `carrier_version` bigint(20) unsigned NOT NULL,
  `dataset_sha256` binary(32) NOT NULL,
  `package_sha256` binary(32) NOT NULL,
  `payload_sha256` binary(32) NOT NULL,
  `package_size_bytes` bigint(20) unsigned NOT NULL,
  `payload_size_bytes` bigint(20) unsigned NOT NULL,
  `apn_rows` bigint(20) unsigned NOT NULL,
  `carrier_rows` bigint(20) unsigned NOT NULL,
  `manifest_json` longtext NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `storage_key` varchar(255) NOT NULL,
  `release_notes` mediumtext DEFAULT NULL,
  `created_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `published_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `published_at` datetime(3) DEFAULT NULL,
  `withdrawn_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `withdrawn_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_apn_data_releases_public_id` (`public_id`),
  UNIQUE KEY `uq_apn_data_releases_package` (`package_sha256`),
  KEY `idx_apn_data_releases_compatible` (`status`,`logic_sha256`,`provider_schema`),
  KEY `{{table_prefix}}fk_apn_data_releases_created` (`created_by_user_id`),
  KEY `{{table_prefix}}fk_apn_data_releases_published` (`published_by_user_id`),
  KEY `{{table_prefix}}fk_apn_data_releases_withdrawn` (`withdrawn_by_user_id`),
  CONSTRAINT `{{table_prefix}}fk_apn_data_releases_created` FOREIGN KEY (`created_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_apn_data_releases_published` FOREIGN KEY (`published_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_apn_data_releases_withdrawn` FOREIGN KEY (`withdrawn_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_apn_data_releases_status` CHECK (`status` in ('draft','published','withdrawn')),
  CONSTRAINT `chk_apn_data_releases_manifest` CHECK (json_valid(`manifest_json`)),
  CONSTRAINT `chk_apn_data_releases_sizes` CHECK (`package_size_bytes` > 0 and `payload_size_bytes` > 0),
  CONSTRAINT `chk_apn_data_releases_versions` CHECK (`provider_schema` <= 4294967295 and `apn_version` <= 4294967295 and `carrier_version` <= 4294967295)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_types` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `owner_user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` mediumtext DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_device_types_public_id` (`public_id`),
  UNIQUE KEY `uq_device_types_owner_id` (`owner_user_id`,`id`),
  KEY `idx_device_types_owner` (`owner_user_id`),
  CONSTRAINT `{{table_prefix}}fk_device_types_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `{{table_prefix}}users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}firmware_releases` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `version` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL,
  `board_target` varchar(64) NOT NULL,
  `board_revision` varchar(64) NOT NULL DEFAULT '',
  `original_filename` varchar(255) NOT NULL,
  `storage_key` varchar(255) NOT NULL,
  `package_size_bytes` bigint(20) unsigned NOT NULL,
  `package_sha256` binary(32) NOT NULL,
  `payload_size_bytes` bigint(20) unsigned NOT NULL,
  `payload_sha256` binary(32) NOT NULL,
  `build_reference` varchar(255) DEFAULT NULL,
  `release_notes` mediumtext DEFAULT NULL,
  `created_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `published_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `published_at` datetime(3) DEFAULT NULL,
  `withdrawn_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `withdrawn_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_firmware_releases_public_id` (`public_id`),
  UNIQUE KEY `uq_firmware_releases_target_version` (`board_target`,`version`,`board_revision`),
  KEY `idx_firmware_releases_status` (`status`,`board_target`,`board_revision`),
  KEY `{{table_prefix}}fk_firmware_releases_created_by` (`created_by_user_id`),
  KEY `{{table_prefix}}fk_firmware_releases_published_by` (`published_by_user_id`),
  KEY `{{table_prefix}}fk_firmware_releases_withdrawn_by` (`withdrawn_by_user_id`),
  CONSTRAINT `{{table_prefix}}fk_firmware_releases_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_firmware_releases_published_by` FOREIGN KEY (`published_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_firmware_releases_withdrawn_by` FOREIGN KEY (`withdrawn_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_firmware_releases_status` CHECK (`status` in ('draft','published','withdrawn')),
  CONSTRAINT `chk_firmware_releases_sizes` CHECK (`package_size_bytes` > 0 and `payload_size_bytes` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}user_email_change_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `new_email` varchar(320) NOT NULL,
  `token_hash` binary(32) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `expires_at` datetime(3) NOT NULL,
  `used_at` datetime(3) DEFAULT NULL,
  `invalidated_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_email_change_tokens_hash` (`token_hash`),
  KEY `idx_user_email_change_tokens_user` (`user_id`,`expires_at`),
  CONSTRAINT `{{table_prefix}}fk_user_email_change_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `{{table_prefix}}users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}user_email_verification_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token_hash` binary(32) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `expires_at` datetime(3) NOT NULL,
  `used_at` datetime(3) DEFAULT NULL,
  `invalidated_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_email_verification_tokens_hash` (`token_hash`),
  KEY `idx_user_email_verification_tokens_user` (`user_id`,`expires_at`),
  CONSTRAINT `{{table_prefix}}fk_user_email_verification_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `{{table_prefix}}users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}user_legal_consents` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `consent_kind` varchar(16) NOT NULL,
  `version` varchar(128) NOT NULL,
  `accepted_at` datetime(3) NOT NULL,
  `source` varchar(32) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_legal_consents_user_kind` (`user_id`,`consent_kind`,`accepted_at`),
  CONSTRAINT `{{table_prefix}}fk_user_legal_consents_user` FOREIGN KEY (`user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_user_legal_consents_kind` CHECK (`consent_kind` in ('terms','privacy'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}user_password_reset_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token_hash` binary(32) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `expires_at` datetime(3) NOT NULL,
  `used_at` datetime(3) DEFAULT NULL,
  `invalidated_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_password_reset_tokens_hash` (`token_hash`),
  KEY `idx_user_password_reset_tokens_user` (`user_id`,`expires_at`),
  CONSTRAINT `{{table_prefix}}fk_user_password_reset_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `{{table_prefix}}users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}user_roles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `role_key` varchar(32) NOT NULL,
  `granted_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `granted_at` datetime(3) NOT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_roles_user_active` (`user_id`,`revoked_at`),
  KEY `idx_user_roles_key_active` (`role_key`,`revoked_at`),
  KEY `{{table_prefix}}fk_user_roles_granted_by` (`granted_by_user_id`),
  CONSTRAINT `{{table_prefix}}fk_user_roles_granted_by` FOREIGN KEY (`granted_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_user_roles_user` FOREIGN KEY (`user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_user_roles_key` CHECK (`role_key` = 'operator')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}user_sessions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token_hash` binary(32) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `last_used_at` datetime(3) NOT NULL,
  `idle_expires_at` datetime(3) NOT NULL,
  `absolute_expires_at` datetime(3) NOT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `revocation_reason` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_sessions_token_hash` (`token_hash`),
  KEY `idx_user_sessions_user_active` (`user_id`,`revoked_at`,`idle_expires_at`),
  CONSTRAINT `{{table_prefix}}fk_user_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `{{table_prefix}}users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}activities` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `device_id` bigint(20) unsigned NOT NULL,
  `created_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `client_activity_id` varchar(255) DEFAULT NULL,
  `activity_type` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL,
  `started_at` datetime(3) DEFAULT NULL,
  `ended_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_activities_public_id` (`public_id`),
  UNIQUE KEY `uq_activities_device_client_id` (`device_id`,`client_activity_id`),
  KEY `idx_activities_device_status_time` (`device_id`,`status`,`started_at`),
  KEY `{{table_prefix}}fk_activities_created_by` (`created_by_user_id`),
  CONSTRAINT `{{table_prefix}}fk_activities_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_activities_status` CHECK (`status` in ('active','paused','completed','cancelled')),
  CONSTRAINT `chk_activities_time_order` CHECK (`ended_at` is null or `started_at` is null or `ended_at` >= `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}activity_positions` (
  `activity_id` bigint(20) unsigned NOT NULL,
  `position_id` bigint(20) unsigned NOT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`activity_id`,`position_id`),
  UNIQUE KEY `uq_activity_positions_position` (`position_id`),
  CONSTRAINT `{{table_prefix}}fk_activity_positions_activity` FOREIGN KEY (`activity_id`) REFERENCES `{{table_prefix}}activities` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_access_grants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `owner_user_id` bigint(20) unsigned NOT NULL,
  `grantee_user_id` bigint(20) unsigned NOT NULL,
  `scope_kind` varchar(16) NOT NULL,
  `device_id` bigint(20) unsigned DEFAULT NULL,
  `permission` varchar(16) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `revoked_by_user_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_device_access_grants_grantee` (`grantee_user_id`,`revoked_at`),
  KEY `idx_device_access_grants_owner_scope` (`owner_user_id`,`scope_kind`,`device_id`,`revoked_at`),
  KEY `{{table_prefix}}fk_device_access_grants_device_owner` (`owner_user_id`,`device_id`),
  KEY `{{table_prefix}}fk_device_access_grants_revoked_by` (`revoked_by_user_id`),
  CONSTRAINT `{{table_prefix}}fk_device_access_grants_grantee` FOREIGN KEY (`grantee_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_device_access_grants_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_device_access_grants_revoked_by` FOREIGN KEY (`revoked_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_device_access_grants_scope` CHECK (`scope_kind` = 'account' and `device_id` is null or `scope_kind` = 'device' and `device_id` is not null),
  CONSTRAINT `chk_device_access_grants_permission` CHECK (`permission` in ('read','manage'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_apn_data_state` (
  `device_id` bigint(20) unsigned NOT NULL,
  `logic_sha256` binary(32) NOT NULL,
  `provider_schema` bigint(20) unsigned NOT NULL,
  `source` varchar(16) NOT NULL,
  `package_sha256` binary(32) DEFAULT NULL,
  `dataset_sha256` binary(32) NOT NULL,
  `apn_version` bigint(20) unsigned NOT NULL,
  `carrier_version` bigint(20) unsigned NOT NULL,
  `reported_at` datetime(3) NOT NULL,
  PRIMARY KEY (`device_id`),
  CONSTRAINT `chk_device_apn_data_state_source` CHECK (`source` = 'embedded' and `package_sha256` is null or `source` = 'package' and `package_sha256` is not null),
  CONSTRAINT `chk_device_apn_data_state_versions` CHECK (`provider_schema` <= 4294967295 and `apn_version` <= 4294967295 and `carrier_version` <= 4294967295)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_commands` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `device_id` bigint(20) unsigned NOT NULL,
  `created_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `command_type` varchar(64) NOT NULL,
  `command_payload` longtext DEFAULT NULL,
  `status` varchar(32) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `delivered_at` datetime(3) DEFAULT NULL,
  `completed_at` datetime(3) DEFAULT NULL,
  `timeout_at` datetime(3) DEFAULT NULL,
  `result_success` tinyint(1) DEFAULT NULL,
  `result_code` varchar(64) DEFAULT NULL,
  `result_payload` longtext DEFAULT NULL,
  `result_validation_status` varchar(64) DEFAULT NULL,
  `result_validation_errors` longtext DEFAULT NULL,
  `result_received_at` datetime(3) DEFAULT NULL,
  `result_payload_hash` binary(32) DEFAULT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_device_commands_public_id` (`public_id`),
  UNIQUE KEY `uq_device_commands_device_id` (`device_id`,`id`),
  KEY `idx_device_commands_device_status` (`device_id`,`status`,`created_at`),
  KEY `{{table_prefix}}fk_device_commands_created_by` (`created_by_user_id`),
  CONSTRAINT `{{table_prefix}}fk_device_commands_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_device_commands_status` CHECK (`status` in ('pending','delivered','successful','failed','timed_out')),
  CONSTRAINT `chk_device_commands_result_success` CHECK (`result_success` is null or `result_success` in (0,1)),
  CONSTRAINT `chk_device_commands_payload_json` CHECK (`command_payload` is null or json_valid(`command_payload`)),
  CONSTRAINT `chk_device_commands_result_json` CHECK (`result_payload` is null or json_valid(`result_payload`)),
  CONSTRAINT `chk_device_commands_result_errors_json` CHECK (`result_validation_errors` is null or json_valid(`result_validation_errors`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}apn_data_assignments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `device_id` bigint(20) unsigned NOT NULL,
  `apn_data_release_id` bigint(20) unsigned NOT NULL,
  `initiated_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `command_id` bigint(20) unsigned NOT NULL,
  `update_policy` varchar(32) NOT NULL,
  `status` varchar(32) NOT NULL,
  `failure_code` varchar(64) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `delivered_at` datetime(3) DEFAULT NULL,
  `download_started_at` datetime(3) DEFAULT NULL,
  `completed_at` datetime(3) DEFAULT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_apn_data_assignments_public_id` (`public_id`),
  UNIQUE KEY `uq_apn_data_assignments_command` (`command_id`),
  KEY `idx_apn_data_assignments_device` (`device_id`,`created_at`),
  KEY `{{table_prefix}}fk_apn_data_assignments_release` (`apn_data_release_id`),
  KEY `{{table_prefix}}fk_apn_data_assignments_actor` (`initiated_by_user_id`),
  KEY `{{table_prefix}}fk_apn_data_assignments_command` (`device_id`,`command_id`),
  CONSTRAINT `{{table_prefix}}fk_apn_data_assignments_actor` FOREIGN KEY (`initiated_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_apn_data_assignments_command` FOREIGN KEY (`device_id`, `command_id`) REFERENCES `{{table_prefix}}device_commands` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_apn_data_assignments_release` FOREIGN KEY (`apn_data_release_id`) REFERENCES `{{table_prefix}}apn_data_releases` (`id`),
  CONSTRAINT `chk_apn_data_assignments_policy` CHECK (`update_policy` in ('wifi_only','any_network')),
  CONSTRAINT `chk_apn_data_assignments_status` CHECK (`status` in ('command_created','delivered','downloading','successful','failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_debug_configuration` (
  `device_id` bigint(20) unsigned NOT NULL,
  `desired_revision` bigint(20) unsigned NOT NULL DEFAULT 0,
  `operation_mode` varchar(16) NOT NULL DEFAULT 'off',
  `applied_revision` bigint(20) unsigned DEFAULT NULL,
  `applied_operation_mode` varchar(16) DEFAULT NULL,
  `last_command_id` bigint(20) unsigned DEFAULT NULL,
  `updated_at` datetime(3) NOT NULL,
  `applied_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`device_id`),
  KEY `{{table_prefix}}fk_debug_configuration_command` (`last_command_id`),
  CONSTRAINT `{{table_prefix}}fk_debug_configuration_command` FOREIGN KEY (`last_command_id`) REFERENCES `{{table_prefix}}device_commands` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_operation_mode_desired` CHECK (`operation_mode` in ('off','heartbeat','debug','debug_awake')),
  CONSTRAINT `chk_operation_mode_applied` CHECK (`applied_revision` is null and `applied_operation_mode` is null and `applied_at` is null or `applied_revision` is not null and `applied_operation_mode` in ('off','heartbeat','debug','debug_awake') and `applied_at` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_firmware_state` (
  `device_id` bigint(20) unsigned NOT NULL,
  `firmware_release_id` bigint(20) unsigned DEFAULT NULL,
  `installed_version` varchar(64) NOT NULL,
  `board_target` varchar(64) NOT NULL,
  `board_revision` varchar(64) DEFAULT NULL,
  `sha256` binary(32) NOT NULL,
  `firmware_build` varchar(255) DEFAULT NULL,
  `reported_at` datetime(3) NOT NULL,
  `rollback` tinyint(1) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`device_id`),
  KEY `{{table_prefix}}fk_device_firmware_state_release` (`firmware_release_id`),
  CONSTRAINT `{{table_prefix}}fk_device_firmware_state_release` FOREIGN KEY (`firmware_release_id`) REFERENCES `{{table_prefix}}firmware_releases` (`id`),
  CONSTRAINT `chk_device_firmware_state_rollback` CHECK (`rollback` in (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_hardware_state` (
  `device_id` bigint(20) unsigned NOT NULL,
  `hardware_instance` varchar(128) DEFAULT NULL,
  `board_target` varchar(64) DEFAULT NULL,
  `board_revision` varchar(64) DEFAULT NULL,
  `mcu` varchar(128) DEFAULT NULL,
  `mcu_revision` int(11) DEFAULT NULL,
  `flash_bytes` bigint(20) unsigned DEFAULT NULL,
  `psram_bytes` bigint(20) unsigned DEFAULT NULL,
  `modem` varchar(128) DEFAULT NULL,
  `modem_firmware` varchar(255) DEFAULT NULL,
  `firmware_version` varchar(64) DEFAULT NULL,
  `firmware_build` varchar(255) DEFAULT NULL,
  `history_evidence_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`history_evidence_json`)),
  `reported_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_share_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `device_id` bigint(20) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `token_prefix` varchar(32) NOT NULL,
  `token_hash` binary(32) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `last_used_at` datetime(3) DEFAULT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_device_share_links_public_id` (`public_id`),
  UNIQUE KEY `uq_device_share_links_token_hash` (`token_hash`),
  KEY `idx_device_share_links_device_active` (`device_id`,`revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_telemetry_module_overrides` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `device_id` bigint(20) unsigned NOT NULL,
  `module_key` varbinary(512) NOT NULL,
  `enabled` tinyint(1) NOT NULL,
  `settings_json` longtext DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_device_telemetry_module_overrides_device_key` (`device_id`,`module_key`),
  CONSTRAINT `chk_device_telemetry_module_overrides_enabled` CHECK (`enabled` in (0,1)),
  CONSTRAINT `chk_device_telemetry_module_overrides_json` CHECK (`settings_json` is null or json_valid(`settings_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `device_id` bigint(20) unsigned NOT NULL,
  `generation_no` bigint(20) unsigned NOT NULL,
  `token_prefix` varchar(32) NOT NULL,
  `token_hash` binary(32) NOT NULL,
  `status` varchar(16) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `last_used_at` datetime(3) DEFAULT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `revocation_reason` varchar(64) DEFAULT NULL,
  `replaced_by_token_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_device_tokens_hash` (`token_hash`),
  UNIQUE KEY `uq_device_tokens_device_generation` (`device_id`,`generation_no`),
  UNIQUE KEY `uq_device_tokens_device_id` (`device_id`,`id`),
  KEY `idx_device_tokens_active` (`device_id`,`status`),
  KEY `{{table_prefix}}fk_device_tokens_replaced_by` (`replaced_by_token_id`),
  CONSTRAINT `{{table_prefix}}fk_device_tokens_replaced_by` FOREIGN KEY (`replaced_by_token_id`) REFERENCES `{{table_prefix}}device_tokens` (`id`),
  CONSTRAINT `chk_device_tokens_status` CHECK (`status` in ('active','revoked'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}devices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `owner_user_id` bigint(20) unsigned NOT NULL,
  `device_type_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `description` mediumtext DEFAULT NULL,
  `last_contact_at` datetime(3) DEFAULT NULL,
  `last_valid_position_id` bigint(20) unsigned DEFAULT NULL,
  `open_command_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `last_boot_report` longtext DEFAULT NULL,
  `last_boot_report_at` datetime(3) DEFAULT NULL,
  `current_measured_at` datetime(3) DEFAULT NULL,
  `current_latitude` decimal(10,7) DEFAULT NULL,
  `current_longitude` decimal(10,7) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_devices_public_id` (`public_id`),
  UNIQUE KEY `uq_devices_owner_id` (`owner_user_id`,`id`),
  KEY `idx_devices_owner` (`owner_user_id`),
  KEY `idx_devices_device_type` (`device_type_id`),
  KEY `{{table_prefix}}fk_devices_open_command` (`id`,`open_command_id`),
  KEY `{{table_prefix}}fk_devices_last_valid_position` (`id`,`last_valid_position_id`),
  CONSTRAINT `{{table_prefix}}fk_devices_device_type` FOREIGN KEY (`device_type_id`) REFERENCES `{{table_prefix}}device_types` (`id`),
  CONSTRAINT `{{table_prefix}}fk_devices_open_command` FOREIGN KEY (`id`, `open_command_id`) REFERENCES `{{table_prefix}}device_commands` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_devices_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_devices_boot_report` CHECK (`last_boot_report` is null and `last_boot_report_at` is null or `last_boot_report` is not null and `last_boot_report_at` is not null and json_valid(`last_boot_report`)),
  CONSTRAINT `chk_devices_current_position` CHECK (`current_measured_at` is null and `current_latitude` is null and `current_longitude` is null or `current_measured_at` is not null and `current_latitude` is not null and `current_longitude` is not null and `current_latitude` between -90 and 90 and `current_longitude` between -180 and 180)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}firmware_update_assignments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `device_id` bigint(20) unsigned NOT NULL,
  `firmware_release_id` bigint(20) unsigned NOT NULL,
  `initiated_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `command_id` bigint(20) unsigned NOT NULL,
  `update_policy` varchar(32) NOT NULL,
  `status` varchar(32) NOT NULL,
  `observed_board_target` varchar(64) NOT NULL,
  `observed_board_revision` varchar(64) DEFAULT NULL,
  `failure_code` varchar(64) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `queued_at` datetime(3) DEFAULT NULL,
  `delivered_at` datetime(3) DEFAULT NULL,
  `download_started_at` datetime(3) DEFAULT NULL,
  `install_started_at` datetime(3) DEFAULT NULL,
  `completed_at` datetime(3) DEFAULT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_firmware_update_assignments_public_id` (`public_id`),
  UNIQUE KEY `uq_firmware_update_assignments_command` (`command_id`),
  UNIQUE KEY `uq_firmware_update_assignments_device_id` (`device_id`,`id`),
  KEY `idx_firmware_update_assignments_device_status` (`device_id`,`status`,`created_at`),
  KEY `{{table_prefix}}fk_firmware_update_assignments_release` (`firmware_release_id`),
  KEY `{{table_prefix}}fk_firmware_update_assignments_initiated_by` (`initiated_by_user_id`),
  KEY `{{table_prefix}}fk_firmware_update_assignments_command` (`device_id`,`command_id`),
  CONSTRAINT `{{table_prefix}}fk_firmware_update_assignments_command` FOREIGN KEY (`device_id`, `command_id`) REFERENCES `{{table_prefix}}device_commands` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_firmware_update_assignments_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`),
  CONSTRAINT `{{table_prefix}}fk_firmware_update_assignments_initiated_by` FOREIGN KEY (`initiated_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `{{table_prefix}}fk_firmware_update_assignments_release` FOREIGN KEY (`firmware_release_id`) REFERENCES `{{table_prefix}}firmware_releases` (`id`),
  CONSTRAINT `chk_firmware_update_assignments_policy` CHECK (`update_policy` in ('wifi_only','any_network')),
  CONSTRAINT `chk_firmware_update_assignments_status` CHECK (`status` in ('pending','command_created','delivered','downloading','installing','successful','failed','rolled_back','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}positions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `device_id` bigint(20) unsigned NOT NULL,
  `device_token_id` bigint(20) unsigned NOT NULL,
  `identity_kind` varchar(32) NOT NULL,
  `recording_id` binary(16) DEFAULT NULL,
  `identity_hash` binary(32) NOT NULL,
  `measured_at` datetime(3) DEFAULT NULL,
  `sequence` bigint(20) unsigned DEFAULT NULL,
  `capture_uptime_ms` bigint(20) unsigned DEFAULT NULL,
  `received_at` datetime(3) NOT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `satellites` bigint(20) unsigned DEFAULT NULL,
  `hdop` double DEFAULT NULL,
  `raw_payload` longtext NOT NULL,
  `payload_hash` binary(32) NOT NULL,
  `ingest_request_hash` binary(32) NOT NULL,
  `batch_index` tinyint(3) unsigned NOT NULL,
  `validation_status` varchar(64) NOT NULL,
  `validation_errors` longtext NOT NULL,
  `usable_position` tinyint(1) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_positions_device_identity` (`device_id`,`identity_hash`),
  UNIQUE KEY `uq_positions_device_id` (`device_id`,`id`),
  UNIQUE KEY `uq_positions_device_recording_sequence` (`device_id`,`recording_id`,`sequence`),
  UNIQUE KEY `uq_positions_device_timestamp_uptime` (`device_id`,`measured_at`,`capture_uptime_ms`),
  KEY `idx_positions_device_measured_at` (`device_id`,`measured_at`,`received_at`,`id`),
  KEY `idx_positions_device_received_at` (`device_id`,`received_at`),
  KEY `idx_positions_device_usable_measured` (`device_id`,`usable_position`,`measured_at`,`id`),
  KEY `{{table_prefix}}fk_positions_device_token` (`device_id`,`device_token_id`),
  CONSTRAINT `{{table_prefix}}fk_positions_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`),
  CONSTRAINT `{{table_prefix}}fk_positions_device_token` FOREIGN KEY (`device_id`, `device_token_id`) REFERENCES `{{table_prefix}}device_tokens` (`device_id`, `id`),
  CONSTRAINT `chk_positions_coordinate_pair` CHECK (`latitude` is null and `longitude` is null or `latitude` is not null and `longitude` is not null),
  CONSTRAINT `chk_positions_latitude` CHECK (`latitude` is null or `latitude` >= -90 and `latitude` <= 90),
  CONSTRAINT `chk_positions_longitude` CHECK (`longitude` is null or `longitude` >= -180 and `longitude` <= 180),
  CONSTRAINT `chk_positions_usable` CHECK (`usable_position` in (0,1)),
  CONSTRAINT `chk_positions_batch_index` CHECK (`batch_index` <= 99),
  CONSTRAINT `chk_positions_satellites` CHECK (`satellites` is null or `satellites` <= 9007199254740991),
  CONSTRAINT `chk_positions_hdop` CHECK (`hdop` is null or `hdop` >= 0),
  CONSTRAINT `chk_positions_json` CHECK (json_valid(`raw_payload`) and json_valid(`validation_errors`)),
  CONSTRAINT `chk_positions_identity_kind` CHECK (`identity_kind` in ('measured_at','recording_sequence','timestamp_uptime','fallback')),
  CONSTRAINT `chk_positions_identity_values` CHECK (`identity_kind` = 'measured_at' and `measured_at` is not null and `recording_id` is null and `sequence` is null and `capture_uptime_ms` is null or `identity_kind` = 'recording_sequence' and `recording_id` is not null and `sequence` is not null and `sequence` <= 9007199254740991 and `capture_uptime_ms` is null or `identity_kind` = 'timestamp_uptime' and `measured_at` is not null and `recording_id` is null and `sequence` is null and `capture_uptime_ms` is not null or `identity_kind` = 'fallback' and `measured_at` is null and `recording_id` is null and `sequence` is null and `capture_uptime_ms` is null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}position_conflicts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `position_id` bigint(20) unsigned DEFAULT NULL,
  `device_id` bigint(20) unsigned NOT NULL,
  `first_device_token_id` bigint(20) unsigned NOT NULL,
  `last_device_token_id` bigint(20) unsigned NOT NULL,
  `identity_kind` varchar(32) NOT NULL,
  `recording_id` binary(16) DEFAULT NULL,
  `identity_hash` binary(32) NOT NULL,
  `measured_at` datetime(3) DEFAULT NULL,
  `sequence` bigint(20) unsigned DEFAULT NULL,
  `capture_uptime_ms` bigint(20) unsigned DEFAULT NULL,
  `baseline_payload_hash` binary(32) NOT NULL,
  `baseline_raw_payload` longtext DEFAULT NULL,
  `conflicting_payload_hash` binary(32) NOT NULL,
  `conflicting_raw_payload` longtext NOT NULL,
  `first_ingest_request_hash` binary(32) NOT NULL,
  `first_batch_index` tinyint(3) unsigned NOT NULL,
  `first_received_at` datetime(3) NOT NULL,
  `last_ingest_request_hash` binary(32) NOT NULL,
  `last_batch_index` tinyint(3) unsigned NOT NULL,
  `last_received_at` datetime(3) NOT NULL,
  `occurrence_count` bigint(20) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_position_conflicts_identity` (`device_id`,`identity_hash`,`baseline_payload_hash`,`conflicting_payload_hash`),
  KEY `idx_position_conflicts_position` (`position_id`),
  KEY `idx_position_conflicts_device_time` (`device_id`,`last_received_at`),
  KEY `{{table_prefix}}fk_position_conflicts_first_token` (`device_id`,`first_device_token_id`),
  KEY `{{table_prefix}}fk_position_conflicts_last_token` (`device_id`,`last_device_token_id`),
  CONSTRAINT `{{table_prefix}}fk_position_conflicts_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`),
  CONSTRAINT `{{table_prefix}}fk_position_conflicts_first_token` FOREIGN KEY (`device_id`, `first_device_token_id`) REFERENCES `{{table_prefix}}device_tokens` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_position_conflicts_last_token` FOREIGN KEY (`device_id`, `last_device_token_id`) REFERENCES `{{table_prefix}}device_tokens` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_position_conflicts_position` FOREIGN KEY (`position_id`) REFERENCES `{{table_prefix}}positions` (`id`),
  CONSTRAINT `chk_position_conflicts_hashes` CHECK (`baseline_payload_hash` <> `conflicting_payload_hash`),
  CONSTRAINT `chk_position_conflicts_json` CHECK ((`baseline_raw_payload` is null or json_valid(`baseline_raw_payload`)) and json_valid(`conflicting_raw_payload`)),
  CONSTRAINT `chk_position_conflicts_batch_indices` CHECK (`first_batch_index` <= 99 and `last_batch_index` <= 99),
  CONSTRAINT `chk_position_conflicts_time_order` CHECK (`last_received_at` >= `first_received_at`),
  CONSTRAINT `chk_position_conflicts_occurrences` CHECK (`occurrence_count` >= 1),
  CONSTRAINT `chk_position_conflicts_identity_kind` CHECK (`identity_kind` in ('measured_at','recording_sequence','timestamp_uptime','fallback')),
  CONSTRAINT `chk_position_conflicts_identity_values` CHECK (`identity_kind` = 'measured_at' and `measured_at` is not null and `recording_id` is null and `sequence` is null and `capture_uptime_ms` is null or `identity_kind` = 'recording_sequence' and `recording_id` is not null and `sequence` is not null and `sequence` <= 9007199254740991 and `capture_uptime_ms` is null or `identity_kind` = 'timestamp_uptime' and `measured_at` is not null and `recording_id` is null and `sequence` is null and `capture_uptime_ms` is not null or `identity_kind` = 'fallback' and `measured_at` is null and `recording_id` is null and `sequence` is null and `capture_uptime_ms` is null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}tracking_recompute_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `device_id` bigint(20) unsigned NOT NULL,
  `from_at` datetime(3) NOT NULL,
  `to_at` datetime(3) NOT NULL,
  `cursor_measured_at` datetime(3) DEFAULT NULL,
  `cursor_position_id` bigint(20) unsigned DEFAULT NULL,
  `state` varchar(16) NOT NULL,
  `algorithm_version` varchar(64) NOT NULL,
  `configuration_json` longtext NOT NULL,
  `state_json` longtext NOT NULL,
  `error_message` varchar(255) DEFAULT NULL,
  `attempt_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `published_at` datetime(3) DEFAULT NULL,
  `work_kind` varchar(16) NOT NULL DEFAULT 'repair',
  `public_id` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `configuration_sha256` binary(32) DEFAULT NULL,
  `input_from_at` datetime(3) DEFAULT NULL,
  `input_to_at` datetime(3) DEFAULT NULL,
  `source_position_id` bigint(20) unsigned DEFAULT NULL,
  `request_json` longtext DEFAULT NULL,
  `result_json` longtext DEFAULT NULL,
  `input_ready` tinyint(1) NOT NULL DEFAULT 1,
  `input_expires_at` datetime(3) DEFAULT NULL,
  `publication_ready` tinyint(1) NOT NULL DEFAULT 0,
  `publication_state_json` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_recompute_jobs_device_id` (`device_id`,`id`),
  UNIQUE KEY `uq_recompute_jobs_public_id` (`public_id`),
  KEY `idx_recompute_jobs_device_state_created` (`device_id`,`state`,`created_at`,`id`),
  KEY `idx_recompute_jobs_state_created` (`state`,`created_at`,`id`),
  KEY `idx_recompute_jobs_device_kind_state` (`device_id`,`work_kind`,`state`,`created_at`,`id`),
  KEY `idx_recompute_jobs_device_configuration` (`device_id`,`state`,`configuration_sha256`,`from_at`,`to_at`),
  CONSTRAINT `{{table_prefix}}fk_recompute_jobs_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_recompute_jobs_time_order` CHECK (`to_at` >= `from_at`),
  CONSTRAINT `chk_recompute_jobs_state` CHECK (`state` in ('pending','running','failed','published')),
  CONSTRAINT `chk_recompute_jobs_json` CHECK (json_valid(`configuration_json`) and json_valid(`state_json`)),
  CONSTRAINT `chk_recompute_jobs_kind` CHECK (`work_kind` in ('ingest','repair','adjustment')),
  CONSTRAINT `chk_recompute_jobs_input_range` CHECK (`input_from_at` is null and `input_to_at` is null or `input_from_at` is not null and `input_to_at` is not null and `input_from_at` <= `input_to_at`),
  CONSTRAINT `chk_recompute_jobs_ingest_range` CHECK (`work_kind` <> 'ingest' or `input_from_at` is not null),
  CONSTRAINT `chk_recompute_jobs_request` CHECK ((`request_json` is null or json_valid(`request_json`)) and (`work_kind` <> 'adjustment' or `request_json` is not null)),
  CONSTRAINT `chk_recompute_jobs_result` CHECK (`result_json` is null or json_valid(`result_json`)),
  CONSTRAINT `chk_adjustment_input_ready` CHECK (`input_ready` = 1 and `input_expires_at` is null or `input_ready` = 0 and `input_expires_at` is not null and `work_kind` = 'adjustment'),
  CONSTRAINT `chk_recompute_publication_state` CHECK (`publication_state_json` is null or json_valid(`publication_state_json`)),
  CONSTRAINT `chk_recompute_publication_ready` CHECK (`publication_ready` = 0 or `work_kind` = 'adjustment' or `publication_state_json` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}motion_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `device_id` bigint(20) unsigned NOT NULL,
  `event_at` datetime(3) NOT NULL,
  `position_id` bigint(20) unsigned DEFAULT NULL,
  `state` varchar(16) NOT NULL,
  `source` varchar(64) NOT NULL,
  `detection_method` varchar(64) NOT NULL,
  `algorithm_version` varchar(64) NOT NULL,
  `confidence` decimal(6,5) DEFAULT NULL,
  `details_json` longtext DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `build_job_id` bigint(20) unsigned DEFAULT NULL,
  `pending_delete_job_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_motion_events_public_id` (`public_id`),
  UNIQUE KEY `uq_motion_events_device_id` (`device_id`,`id`),
  KEY `idx_motion_events_device_time` (`device_id`,`event_at`),
  KEY `{{table_prefix}}fk_motion_events_position` (`position_id`),
  KEY `idx_motion_events_build_job_id` (`build_job_id`),
  KEY `idx_motion_events_device_build_job` (`device_id`,`build_job_id`),
  KEY `idx_motion_events_pending_delete_job` (`device_id`,`pending_delete_job_id`),
  CONSTRAINT `{{table_prefix}}fk_motion_events_build_job` FOREIGN KEY (`device_id`, `build_job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_motion_events_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`),
  CONSTRAINT `{{table_prefix}}fk_motion_events_pending_delete_job` FOREIGN KEY (`device_id`, `pending_delete_job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_motion_events_position` FOREIGN KEY (`position_id`) REFERENCES `{{table_prefix}}positions` (`id`),
  CONSTRAINT `chk_motion_events_state` CHECK (`state` in ('moving','stopped','uncertain')),
  CONSTRAINT `chk_motion_events_confidence` CHECK (`confidence` is null or `confidence` >= 0 and `confidence` <= 1),
  CONSTRAINT `chk_motion_events_details_json` CHECK (`details_json` is null or json_valid(`details_json`)),
  CONSTRAINT `chk_motion_events_pending_delete_job` CHECK (`pending_delete_job_id` is null or `build_job_id` is null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}tracking_adjustment_inputs` (
  `device_id` bigint(20) unsigned NOT NULL,
  `job_id` bigint(20) unsigned NOT NULL,
  `input_ordinal` bigint(20) unsigned NOT NULL,
  `requested_id` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `expected_revision` int(10) unsigned NOT NULL,
  PRIMARY KEY (`job_id`,`input_ordinal`),
  KEY `idx_adjustment_inputs_job` (`device_id`,`job_id`),
  CONSTRAINT `{{table_prefix}}fk_adjustment_inputs_job` FOREIGN KEY (`device_id`, `job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `chk_adjustment_input_revision` CHECK (`expected_revision` > 0),
  CONSTRAINT `chk_adjustment_input_identifier` CHECK (char_length(`requested_id`) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}tracking_adjustment_members` (
  `device_id` bigint(20) unsigned NOT NULL,
  `job_id` bigint(20) unsigned NOT NULL,
  `position_id` bigint(20) unsigned NOT NULL,
  `copy_order` bigint(20) unsigned NOT NULL,
  `measured_at` datetime(3) NOT NULL,
  PRIMARY KEY (`job_id`,`position_id`),
  KEY `idx_adjustment_members_order` (`job_id`,`copy_order`,`measured_at`,`position_id`),
  KEY `idx_adjustment_members_job` (`device_id`,`job_id`),
  KEY `idx_adjustment_members_position` (`device_id`,`position_id`),
  CONSTRAINT `{{table_prefix}}fk_adjustment_members_job` FOREIGN KEY (`device_id`, `job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `{{table_prefix}}fk_adjustment_members_position` FOREIGN KEY (`device_id`, `position_id`) REFERENCES `{{table_prefix}}positions` (`device_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}tracking_adjustment_sources` (
  `device_id` bigint(20) unsigned NOT NULL,
  `job_id` bigint(20) unsigned NOT NULL,
  `source_ordinal` bigint(20) unsigned NOT NULL,
  `source_track_id` bigint(20) unsigned NOT NULL,
  `expected_revision` int(10) unsigned NOT NULL,
  `audit_ordinal` bigint(20) unsigned NOT NULL,
  `source_json` longtext DEFAULT NULL,
  PRIMARY KEY (`job_id`,`source_ordinal`),
  UNIQUE KEY `uq_adjustment_sources_track` (`job_id`,`source_track_id`),
  UNIQUE KEY `uq_adjustment_sources_audit` (`job_id`,`audit_ordinal`),
  KEY `idx_adjustment_sources_job` (`device_id`,`job_id`),
  CONSTRAINT `{{table_prefix}}fk_adjustment_sources_job` FOREIGN KEY (`device_id`, `job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `chk_adjustment_sources_revision` CHECK (`expected_revision` > 0),
  CONSTRAINT `chk_adjustment_sources_json` CHECK (`source_json` is null or json_valid(`source_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}tracking_motion_checkpoints` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `device_id` bigint(20) unsigned NOT NULL,
  `checkpoint_version` smallint(5) unsigned NOT NULL DEFAULT 1,
  `configuration_sha256` binary(32) NOT NULL,
  `configuration_json` longtext NOT NULL,
  `source_position_id` bigint(20) unsigned NOT NULL,
  `cursor_measured_at` datetime(3) NOT NULL,
  `cursor_position_id` bigint(20) unsigned NOT NULL,
  `state_json` longtext NOT NULL,
  `build_job_id` bigint(20) unsigned DEFAULT NULL,
  `publication_key` bigint(20) unsigned NOT NULL DEFAULT 0,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tracking_checkpoint_scope` (`device_id`,`configuration_sha256`,`cursor_position_id`,`publication_key`),
  KEY `idx_tracking_checkpoint_time` (`device_id`,`configuration_sha256`,`cursor_measured_at`,`cursor_position_id`),
  KEY `idx_tracking_checkpoint_cursor` (`device_id`,`cursor_position_id`),
  KEY `idx_tracking_checkpoint_build` (`device_id`,`build_job_id`),
  CONSTRAINT `{{table_prefix}}fk_tracking_checkpoint_build` FOREIGN KEY (`device_id`, `build_job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `{{table_prefix}}fk_tracking_checkpoint_cursor` FOREIGN KEY (`device_id`, `cursor_position_id`) REFERENCES `{{table_prefix}}positions` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `{{table_prefix}}fk_tracking_checkpoint_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_tracking_checkpoint_json` CHECK (json_valid(`configuration_json`) and json_valid(`state_json`)),
  CONSTRAINT `chk_tracking_checkpoint_scope` CHECK (`publication_key` = coalesce(`build_job_id`,0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}tracks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(64) NOT NULL,
  `device_id` bigint(20) unsigned NOT NULL,
  `start_position_id` bigint(20) unsigned DEFAULT NULL,
  `end_position_id` bigint(20) unsigned DEFAULT NULL,
  `start_at` datetime(3) DEFAULT NULL,
  `end_at` datetime(3) DEFAULT NULL,
  `status` varchar(16) NOT NULL,
  `detection_method` varchar(64) NOT NULL,
  `algorithm_version` varchar(64) NOT NULL,
  `revision` int(10) unsigned NOT NULL,
  `manually_edited` tinyint(1) NOT NULL,
  `superseded_by_track_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `build_job_id` bigint(20) unsigned DEFAULT NULL,
  `pending_supersede_job_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tracks_public_id` (`public_id`),
  UNIQUE KEY `uq_tracks_device_id` (`device_id`,`id`),
  KEY `idx_tracks_device_status_start` (`device_id`,`status`,`start_at`),
  KEY `idx_tracks_superseded_by` (`superseded_by_track_id`),
  KEY `{{table_prefix}}fk_tracks_start_position` (`start_position_id`),
  KEY `{{table_prefix}}fk_tracks_end_position` (`end_position_id`),
  KEY `idx_tracks_build_job_id` (`build_job_id`),
  KEY `idx_tracks_device_build_job` (`device_id`,`build_job_id`),
  KEY `idx_tracks_pending_supersede_job` (`device_id`,`pending_supersede_job_id`),
  CONSTRAINT `{{table_prefix}}fk_tracks_build_job` FOREIGN KEY (`device_id`, `build_job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_tracks_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`),
  CONSTRAINT `{{table_prefix}}fk_tracks_end_position` FOREIGN KEY (`end_position_id`) REFERENCES `{{table_prefix}}positions` (`id`),
  CONSTRAINT `{{table_prefix}}fk_tracks_pending_supersede_job` FOREIGN KEY (`device_id`, `pending_supersede_job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_tracks_start_position` FOREIGN KEY (`start_position_id`) REFERENCES `{{table_prefix}}positions` (`id`),
  CONSTRAINT `{{table_prefix}}fk_tracks_superseded_by` FOREIGN KEY (`superseded_by_track_id`) REFERENCES `{{table_prefix}}tracks` (`id`),
  CONSTRAINT `chk_tracks_status` CHECK (`status` in ('provisional','confirmed','superseded','invalid')),
  CONSTRAINT `chk_tracks_time_order` CHECK (`end_at` is null or `start_at` is null or `end_at` >= `start_at`),
  CONSTRAINT `chk_tracks_manually_edited` CHECK (`manually_edited` in (0,1)),
  CONSTRAINT `chk_tracks_pending_supersede_job` CHECK (`pending_supersede_job_id` is null or `build_job_id` is null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}track_adjustments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `device_id` bigint(20) unsigned NOT NULL,
  `track_id` bigint(20) unsigned DEFAULT NULL,
  `performed_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(32) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `details_json` longtext NOT NULL,
  `source_job_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_track_adjustments_device_time` (`device_id`,`created_at`),
  KEY `{{table_prefix}}fk_track_adjustments_track` (`track_id`),
  KEY `{{table_prefix}}fk_track_adjustments_user` (`performed_by_user_id`),
  KEY `idx_track_adjustments_source_job` (`device_id`,`source_job_id`),
  CONSTRAINT `{{table_prefix}}fk_track_adjustments_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`),
  CONSTRAINT `{{table_prefix}}fk_track_adjustments_source_job` FOREIGN KEY (`device_id`, `source_job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`),
  CONSTRAINT `{{table_prefix}}fk_track_adjustments_track` FOREIGN KEY (`track_id`) REFERENCES `{{table_prefix}}tracks` (`id`),
  CONSTRAINT `{{table_prefix}}fk_track_adjustments_user` FOREIGN KEY (`performed_by_user_id`) REFERENCES `{{table_prefix}}users` (`id`),
  CONSTRAINT `chk_track_adjustments_action` CHECK (`action` in ('split','merge','change_start','change_end','confirm','invalidate')),
  CONSTRAINT `chk_track_adjustments_details_json` CHECK (json_valid(`details_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}track_positions` (
  `track_id` bigint(20) unsigned NOT NULL,
  `position_id` bigint(20) unsigned NOT NULL,
  `position_order` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`track_id`,`position_id`),
  KEY `idx_track_positions_position` (`position_id`,`track_id`),
  KEY `idx_track_positions_order` (`track_id`,`position_order`,`position_id`),
  CONSTRAINT `{{table_prefix}}fk_track_positions_position` FOREIGN KEY (`position_id`) REFERENCES `{{table_prefix}}positions` (`id`),
  CONSTRAINT `{{table_prefix}}fk_track_positions_track` FOREIGN KEY (`track_id`) REFERENCES `{{table_prefix}}tracks` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{table_prefix}}tracking_device_progress` (
  `device_id` bigint(20) unsigned NOT NULL,
  `checkpoint_version` smallint(5) unsigned NOT NULL DEFAULT 1,
  `configuration_sha256` binary(32) NOT NULL,
  `configuration_json` longtext NOT NULL,
  `source_position_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `cursor_measured_at` datetime(3) DEFAULT NULL,
  `cursor_position_id` bigint(20) unsigned DEFAULT NULL,
  `state_json` longtext NOT NULL,
  `open_track_id` bigint(20) unsigned DEFAULT NULL,
  `open_track_revision` int(10) unsigned DEFAULT NULL,
  `start_event_id` bigint(20) unsigned DEFAULT NULL,
  `build_job_id` bigint(20) unsigned DEFAULT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`device_id`),
  KEY `idx_tracking_progress_cursor` (`device_id`,`cursor_position_id`),
  KEY `idx_tracking_progress_track` (`device_id`,`open_track_id`),
  KEY `idx_tracking_progress_event` (`device_id`,`start_event_id`),
  KEY `idx_tracking_progress_build` (`device_id`,`build_job_id`),
  CONSTRAINT `{{table_prefix}}fk_tracking_progress_build` FOREIGN KEY (`device_id`, `build_job_id`) REFERENCES `{{table_prefix}}tracking_recompute_jobs` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `{{table_prefix}}fk_tracking_progress_cursor` FOREIGN KEY (`device_id`, `cursor_position_id`) REFERENCES `{{table_prefix}}positions` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `{{table_prefix}}fk_tracking_progress_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `{{table_prefix}}fk_tracking_progress_event` FOREIGN KEY (`device_id`, `start_event_id`) REFERENCES `{{table_prefix}}motion_events` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `{{table_prefix}}fk_tracking_progress_track` FOREIGN KEY (`device_id`, `open_track_id`) REFERENCES `{{table_prefix}}tracks` (`device_id`, `id`) ON DELETE CASCADE,
  CONSTRAINT `chk_tracking_progress_json` CHECK (json_valid(`configuration_json`) and json_valid(`state_json`)),
  CONSTRAINT `chk_tracking_progress_cursor` CHECK (`cursor_measured_at` is null = (`cursor_position_id` is null)),
  CONSTRAINT `chk_tracking_progress_track` CHECK (`open_track_id` is null = (`open_track_revision` is null)),
  CONSTRAINT `chk_tracking_progress_revision` CHECK (`open_track_revision` is null or `open_track_revision` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `{{table_prefix}}activities` ADD CONSTRAINT `{{table_prefix}}fk_activities_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}activity_positions` ADD CONSTRAINT `{{table_prefix}}fk_activity_positions_position` FOREIGN KEY (`position_id`) REFERENCES `{{table_prefix}}positions` (`id`);

ALTER TABLE `{{table_prefix}}device_access_grants` ADD CONSTRAINT `{{table_prefix}}fk_device_access_grants_device_owner` FOREIGN KEY (`owner_user_id`, `device_id`) REFERENCES `{{table_prefix}}devices` (`owner_user_id`, `id`);

ALTER TABLE `{{table_prefix}}device_apn_data_state` ADD CONSTRAINT `{{table_prefix}}fk_device_apn_data_state_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}device_commands` ADD CONSTRAINT `{{table_prefix}}fk_device_commands_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}apn_data_assignments` ADD CONSTRAINT `{{table_prefix}}fk_apn_data_assignments_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}device_debug_configuration` ADD CONSTRAINT `{{table_prefix}}fk_debug_configuration_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`) ON DELETE CASCADE;

ALTER TABLE `{{table_prefix}}device_firmware_state` ADD CONSTRAINT `{{table_prefix}}fk_device_firmware_state_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}device_hardware_state` ADD CONSTRAINT `{{table_prefix}}fk_device_hardware_state_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}device_share_links` ADD CONSTRAINT `{{table_prefix}}fk_device_share_links_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}device_telemetry_module_overrides` ADD CONSTRAINT `{{table_prefix}}fk_device_telemetry_module_overrides_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}device_tokens` ADD CONSTRAINT `{{table_prefix}}fk_device_tokens_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`);

ALTER TABLE `{{table_prefix}}devices` ADD CONSTRAINT `{{table_prefix}}fk_devices_last_valid_position` FOREIGN KEY (`id`, `last_valid_position_id`) REFERENCES `{{table_prefix}}positions` (`device_id`, `id`);
