<?php
http_response_code(404);
exit;
__halt_compiler();
CREATE TABLE IF NOT EXISTS `{{table_prefix}}device_track_configuration` (
  `device_id` bigint(20) unsigned NOT NULL,
  `stopped_seconds` int(10) unsigned NOT NULL DEFAULT 600,
  `stillness_radius_meters` double NOT NULL DEFAULT 50,
  `minimum_movement_meters` double NOT NULL DEFAULT 100,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`device_id`),
  CONSTRAINT `{{table_prefix}}fk_device_track_configuration_device` FOREIGN KEY (`device_id`) REFERENCES `{{table_prefix}}devices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_device_track_configuration_stopped_seconds` CHECK (`stopped_seconds` >= 60 and `stopped_seconds` <= 3600),
  CONSTRAINT `chk_device_track_configuration_stillness_radius` CHECK (`stillness_radius_meters` >= 5 and `stillness_radius_meters` <= 500),
  CONSTRAINT `chk_device_track_configuration_minimum_movement` CHECK (`minimum_movement_meters` >= 10 and `minimum_movement_meters` <= 5000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
