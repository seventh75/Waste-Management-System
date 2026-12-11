-- Smart Waste Management System (SWMS) Database Schema
-- Clean, import-ready SQL for MariaDB / MySQL (XAMPP / phpMyAdmin)

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+08:00";

CREATE DATABASE IF NOT EXISTS `smart_waste` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `smart_waste`;

-- --------------------------------------------------------
-- 1. users (Login & User Management)
-- --------------------------------------------------------
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `collection_logs`;
DROP TABLE IF EXISTS `collection_schedules`;
DROP TABLE IF EXISTS `waste_records`;
DROP TABLE IF EXISTS `sensor_readings`;
DROP TABLE IF EXISTS `devices`;
DROP TABLE IF EXISTS `waste_bins`;
DROP TABLE IF EXISTS `users`;

CREATE TABLE `users` (
  `user_id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `full_name` varchar(100) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','collector','viewer') NOT NULL DEFAULT 'admin',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uniq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Default seeded accounts:
--   BSIT3D@gmail.com / BSIT3D (admin)
--   admin@swms.local / admin1234 (admin)
--   collector@swms.local / collector123 (collector)
INSERT INTO `users` (`user_id`, `full_name`, `email`, `password_hash`, `role`, `is_active`) VALUES
(1, 'BSIT 3D Admin', 'BSIT3D@gmail.com', '$2y$10$x9YSpCQ0aP/7w51Bh92P/e33Bsoda4qqHVSNdWTkfKzVpWYB9bdfK', 'admin', 1),
(2, 'Julius (System Admin)', 'admin@swms.local', '$2y$10$iFgKoG9mLmzOrNHrrNhsXeOppOOueCqQbzawirwqsl5qlMGBR.QW2', 'admin', 1),
(3, 'Utility Collector A', 'collector@swms.local', '$2y$10$pXaNei2PNobCU8wijSYsU.99RxLl29v7Pndh5/8aOcHnIGh/ejuj.', 'collector', 1);

-- --------------------------------------------------------
-- 2. waste_bins (Bin Management)
-- --------------------------------------------------------
CREATE TABLE `waste_bins` (
  `bin_id` tinyint(3) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bin_code` varchar(20) NOT NULL,
  `location` varchar(150) DEFAULT NULL,
  `max_weight_kg` decimal(6,2) NOT NULL DEFAULT 10.00,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `installed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`bin_id`),
  UNIQUE KEY `bin_code` (`bin_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `waste_bins` (`bin_id`, `bin_code`, `location`, `max_weight_kg`, `is_active`, `installed_at`) VALUES
(1, 'BIN_01', 'Bin 1 - General / Dry Waste', 10.00, 1, '2026-12-10 17:35:06'),
(2, 'BIN_02', 'Bin 2 - Recyclable / Wet Waste', 10.00, 1, '2026-12-10 17:35:06');

-- --------------------------------------------------------
-- 3. devices (Sensor and Device Monitoring)
-- --------------------------------------------------------
CREATE TABLE `devices` (
  `device_id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bin_id` tinyint(3) UNSIGNED NOT NULL,
  `device_code` varchar(40) NOT NULL,
  `board_type` varchar(60) NOT NULL DEFAULT 'ESP32 DevKitC V4',
  `firmware_mode` varchar(30) NOT NULL DEFAULT 'manual_lid',
  `ip_address` varchar(45) DEFAULT NULL,
  `wifi_rssi` smallint(6) DEFAULT NULL,
  `lid_state` varchar(20) DEFAULT NULL,
  `is_online` tinyint(1) NOT NULL DEFAULT 0,
  `last_seen_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`device_id`),
  UNIQUE KEY `uniq_devices_bin` (`bin_id`),
  UNIQUE KEY `uniq_devices_code` (`device_code`),
  CONSTRAINT `fk_devices_bin` FOREIGN KEY (`bin_id`) REFERENCES `waste_bins` (`bin_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `devices` (`device_id`, `bin_id`, `device_code`, `board_type`, `firmware_mode`, `is_online`) VALUES
(1, 1, 'ESP32_BIN_01', 'ESP32 DevKitC V4', 'manual_lid', 0),
(2, 2, 'ESP32_BIN_02', 'ESP32 DevKitC V4', 'manual_lid', 0);

-- --------------------------------------------------------
-- 4. sensor_readings (Telemetry History)
-- --------------------------------------------------------
CREATE TABLE `sensor_readings` (
  `reading_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bin_id` tinyint(3) UNSIGNED NOT NULL,
  `recorded_at` datetime NOT NULL DEFAULT current_timestamp(),
  `distance_cm` decimal(7,2) DEFAULT NULL,
  `presence_cm` decimal(7,2) DEFAULT NULL,
  `fill_percent` decimal(5,2) DEFAULT NULL,
  `weight_kg` decimal(8,3) DEFAULT NULL,
  `ir_detected` tinyint(1) DEFAULT NULL,
  `bin_status` enum('normal','near_full','full','error') NOT NULL DEFAULT 'normal',
  `led_on` tinyint(1) DEFAULT NULL,
  `buzzer_on` tinyint(1) DEFAULT NULL,
  `lid_state` varchar(20) DEFAULT NULL,
  `lcd_message` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`reading_id`),
  KEY `idx_readings_bin_time` (`bin_id`,`recorded_at`),
  CONSTRAINT `fk_readings_bin` FOREIGN KEY (`bin_id`) REFERENCES `waste_bins` (`bin_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- 5. waste_records (Deposit & Removal Events)
-- --------------------------------------------------------
CREATE TABLE `waste_records` (
  `waste_record_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bin_id` tinyint(3) UNSIGNED NOT NULL,
  `detected_at` datetime NOT NULL DEFAULT current_timestamp(),
  `weight_added_kg` decimal(8,3) DEFAULT NULL,
  `event_type` enum('deposit','removed','manual_entry') NOT NULL DEFAULT 'deposit',
  `waste_type` varchar(50) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`waste_record_id`),
  KEY `idx_waste_records_bin_time` (`bin_id`,`detected_at`),
  CONSTRAINT `fk_waste_records_bin` FOREIGN KEY (`bin_id`) REFERENCES `waste_bins` (`bin_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- 6. collection_schedules (Pickup Schedules)
-- --------------------------------------------------------
CREATE TABLE `collection_schedules` (
  `schedule_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bin_id` tinyint(3) UNSIGNED NOT NULL,
  `scheduled_at` datetime NOT NULL,
  `assigned_to` varchar(100) DEFAULT NULL,
  `status` enum('scheduled','completed','cancelled') NOT NULL DEFAULT 'scheduled',
  `notes` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`schedule_id`),
  KEY `idx_schedules_bin_time` (`bin_id`,`scheduled_at`),
  CONSTRAINT `fk_schedules_bin` FOREIGN KEY (`bin_id`) REFERENCES `waste_bins` (`bin_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- 7. collection_logs (Completed Pickups)
-- --------------------------------------------------------
CREATE TABLE `collection_logs` (
  `collection_log_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bin_id` tinyint(3) UNSIGNED NOT NULL,
  `schedule_id` bigint(20) UNSIGNED DEFAULT NULL,
  `collected_at` datetime NOT NULL DEFAULT current_timestamp(),
  `collected_by` varchar(100) DEFAULT NULL,
  `weight_collected_kg` decimal(8,3) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`collection_log_id`),
  KEY `idx_collection_logs_bin_time` (`bin_id`,`collected_at`),
  KEY `fk_collection_logs_schedule` (`schedule_id`),
  CONSTRAINT `fk_collection_logs_bin` FOREIGN KEY (`bin_id`) REFERENCES `waste_bins` (`bin_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_collection_logs_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `collection_schedules` (`schedule_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- 8. notifications (Alerts & Reminders)
-- --------------------------------------------------------
CREATE TABLE `notifications` (
  `notification_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `bin_id` tinyint(3) UNSIGNED DEFAULT NULL,
  `notification_type` enum('bin_near_full','bin_full','collection_reminder','sensor_error','system') NOT NULL,
  `channel` enum('dashboard','email','sms') NOT NULL DEFAULT 'dashboard',
  `title` varchar(120) NOT NULL,
  `message` varchar(500) NOT NULL,
  `status` enum('pending','sent','failed') NOT NULL DEFAULT 'pending',
  `recipient` varchar(150) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  `read_at` datetime DEFAULT NULL,
  `error_message` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`notification_id`),
  KEY `idx_notifications_status_created` (`status`,`created_at`),
  KEY `idx_notifications_bin_created` (`bin_id`,`created_at`),
  CONSTRAINT `fk_notifications_bin` FOREIGN KEY (`bin_id`) REFERENCES `waste_bins` (`bin_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

COMMIT;
