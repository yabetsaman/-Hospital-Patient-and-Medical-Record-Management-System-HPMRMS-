-- ======================================================
-- HPMRMS DATABASE BACKUP
-- ======================================================
-- Database: hospital_management
-- Generated: 2026-12-31 07:48:32
-- Format: SQL

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;


-- TABLE: admissions
DROP TABLE IF EXISTS `admissions`;
CREATE TABLE `admissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `room_id` int(11) NOT NULL,
  `admitted_on` datetime NOT NULL,
  `discharged_on` datetime DEFAULT NULL,
  `notes` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `patient_id` (`patient_id`),
  KEY `room_id` (`room_id`),
  CONSTRAINT `admissions_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE,
  CONSTRAINT `admissions_ibfk_2` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `admissions` (`id`, `patient_id`, `room_id`, `admitted_on`, `discharged_on`, `notes`) VALUES ('1', '3', '2', '2025-02-10 08:30:00', NULL, 'Observation after minor surgery');
INSERT INTO `admissions` (`id`, `patient_id`, `room_id`, `admitted_on`, `discharged_on`, `notes`) VALUES ('2', '4', '3', '2025-01-25 14:00:00', '2025-02-02 10:00:00', 'Post-op recovery complete');
INSERT INTO `admissions` (`id`, `patient_id`, `room_id`, `admitted_on`, `discharged_on`, `notes`) VALUES ('3', '3', '5', '2025-03-05 09:15:00', NULL, 'Routine newborn observation');


-- TABLE: appointments
DROP TABLE IF EXISTS `appointments`;
CREATE TABLE `appointments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `doctor_id` int(11) NOT NULL,
  `appointment_date` datetime NOT NULL,
  `status` enum('SCHEDULED','CHECKED_IN','IN_CONSULTATION','COMPLETED','CANCELLED','NO_SHOW') NOT NULL DEFAULT 'SCHEDULED',
  `notes` text DEFAULT NULL,
  `cancellation_reason` varchar(500) DEFAULT NULL,
  `cancelled_by` int(11) DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `patient_id` (`patient_id`),
  KEY `idx_appointments_doctor_date_status` (`doctor_id`,`appointment_date`,`status`),
  CONSTRAINT `appointments_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE,
  CONSTRAINT `appointments_ibfk_2` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `appointments` (`id`, `patient_id`, `doctor_id`, `appointment_date`, `status`, `notes`, `cancellation_reason`, `cancelled_by`, `cancelled_at`) VALUES ('1', '1', '1', '2025-02-15 10:00:00', 'COMPLETED', 'Follow-up for hypertension', NULL, NULL, NULL);
INSERT INTO `appointments` (`id`, `patient_id`, `doctor_id`, `appointment_date`, `status`, `notes`, `cancellation_reason`, `cancelled_by`, `cancelled_at`) VALUES ('2', '3', '4', '2025-02-18 11:30:00', 'SCHEDULED', 'Knee pain evaluation', NULL, NULL, NULL);
INSERT INTO `appointments` (`id`, `patient_id`, `doctor_id`, `appointment_date`, `status`, `notes`, `cancellation_reason`, `cancelled_by`, `cancelled_at`) VALUES ('3', '3', '3', '2025-03-05 09:00:00', 'COMPLETED', 'Well child visit', NULL, NULL, NULL);
INSERT INTO `appointments` (`id`, `patient_id`, `doctor_id`, `appointment_date`, `status`, `notes`, `cancellation_reason`, `cancelled_by`, `cancelled_at`) VALUES ('4', '4', '2', '2025-04-01 15:00:00', 'CANCELLED', 'Patient requested reschedule', NULL, NULL, NULL);
INSERT INTO `appointments` (`id`, `patient_id`, `doctor_id`, `appointment_date`, `status`, `notes`, `cancellation_reason`, `cancelled_by`, `cancelled_at`) VALUES ('5', '4', '1', '2025-05-12 13:45:00', 'SCHEDULED', 'Chest pain assessment', NULL, NULL, NULL);
INSERT INTO `appointments` (`id`, `patient_id`, `doctor_id`, `appointment_date`, `status`, `notes`, `cancellation_reason`, `cancelled_by`, `cancelled_at`) VALUES ('6', '4', '3', '2026-12-09 15:39:00', 'COMPLETED', 'fhfhgjhn', NULL, NULL, NULL);


-- TABLE: audit_logs
DROP TABLE IF EXISTS `audit_logs`;
CREATE TABLE `audit_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `action_type` varchar(64) NOT NULL,
  `table_name` varchar(64) NOT NULL,
  `record_id` varchar(64) DEFAULT NULL,
  `old_values_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`old_values_json`)),
  `new_values_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`new_values_json`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_audit_user` (`user_id`),
  KEY `idx_audit_table_record` (`table_name`,`record_id`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=92 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('1', '2', 'LOGIN', 'users', '2', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-27 04:24:47');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('2', '2', 'TREATMENT_UPDATE', 'treatments', '5', '{\"id\":5,\"patient_id\":6,\"doctor_id\":1,\"appointment_id\":5,\"diagnosis\":\"Chest pain - atypical, further tests ordered 123 yabets aman\",\"treatment_date\":\"2025-05-12\"}', '{\"id\":5,\"patient_id\":6,\"doctor_id\":1,\"appointment_id\":5,\"diagnosis\":\"Chest pain - atypical, further tests ordered 123 yabets aman tibeso\",\"treatment_date\":\"2025-05-12\"}', '::1', '2026-12-27 04:36:35');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('3', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-27 05:45:29');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('4', '4', 'LOGIN', 'users', '4', NULL, '{\"role_code\":\"STAFF\"}', '::1', '2026-12-27 06:04:50');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('5', '2', 'LOGIN', 'users', '2', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-27 06:05:37');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('6', '2', 'CREATE', 'lab_orders', '1', NULL, '{\":pid\":3,\":tname\":\"CBC\",\":status\":\"ORDERED\",\":notes\":null}', '::1', '2026-12-27 06:12:34');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('7', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-27 06:14:49');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('8', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-27 15:28:18');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('9', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-27 15:30:19');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('10', '4', 'LOGIN', 'users', '4', NULL, '{\"role_code\":\"STAFF\"}', '::1', '2026-12-27 15:38:07');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('11', '2', 'LOGIN', 'users', '2', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-27 15:42:29');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('12', '2', 'LOGIN', 'users', '2', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-27 16:08:14');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('13', '2', 'CREATE', 'lab_orders', '2', NULL, '{\":pid\":6,\":tname\":\"lipid\",\":status\":\"ORDERED\",\":notes\":\"note\"}', '::1', '2026-12-27 16:09:23');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('14', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-27 16:10:16');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('15', '5', 'LOGIN', 'users', '5', NULL, '{\"role_code\":\"LAB\"}', '::1', '2026-12-27 16:20:13');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('16', '5', 'UPDATE', 'lab_orders', '2', '{\"order_id\":2,\"patient_id\":6,\"doctor_id\":null,\"test_name\":\"lipid\",\"priority\":\"routine\",\"status\":\"ORDERED\",\"notes\":\"note\",\"ordered_at\":\"2026-12-27 16:09:23\"}', '{\"status\":\"RESULT_ENTERED\",\"result_text\":\"dfgfh\"}', '::1', '2026-12-27 16:23:40');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('17', '5', 'UPDATE', 'lab_orders', '1', '{\"order_id\":1,\"patient_id\":3,\"doctor_id\":null,\"test_name\":\"CBC\",\"priority\":\"routine\",\"status\":\"ORDERED\",\"notes\":null,\"ordered_at\":\"2026-12-27 06:12:34\"}', '{\"status\":\"RESULT_ENTERED\",\"result_text\":\"dzdcg\"}', '::1', '2026-12-27 16:23:46');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('18', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-27 16:24:09');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('19', '8', 'LOGIN', 'users', '8', NULL, '{\"role_code\":\"RECEPTIONIST\"}', '::1', '2026-12-27 16:42:35');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('20', '6', 'LOGIN', 'users', '6', NULL, '{\"role_code\":\"MRO\"}', '::1', '2026-12-27 16:43:51');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('21', '6', 'PATIENT_MERGE', 'patients', '6', '{\"source_patient_id\":6,\"target_patient_id\":4}', '{\"merged_into\":4,\"moved_counts\":{\"appointments\":2,\"treatments\":1,\"admissions\":0,\"lab_orders\":1,\"vital_signs\":0},\"reason\":\"ችቭችብ\"}', '::1', '2026-12-27 16:57:59');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('22', '6', 'PATIENT_MERGE', 'patients', '5', '{\"source_patient_id\":5,\"target_patient_id\":4}', '{\"merged_into\":4,\"moved_counts\":{\"appointments\":0,\"treatments\":1,\"admissions\":1,\"lab_orders\":0,\"vital_signs\":0},\"reason\":\"ችሽፍችቭህብ\"}', '::1', '2026-12-27 17:08:52');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('23', '6', 'PATIENT_MERGE', 'patients', '2', '{\"source_patient_id\":2,\"target_patient_id\":3}', '{\"merged_into\":3,\"moved_counts\":{\"appointments\":1,\"treatments\":1,\"admissions\":1,\"lab_orders\":0,\"vital_signs\":0},\"reason\":\"final exam\"}', '::1', '2026-12-27 17:10:03');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('24', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-27 18:17:35');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('25', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-27 18:19:06');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('26', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-28 10:56:10');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('27', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-28 11:09:44');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('28', '2', 'LOGIN', 'users', '2', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-28 11:11:41');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('29', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-28 11:13:35');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('30', '5', 'LOGIN', 'users', '5', NULL, '{\"role_code\":\"LAB\"}', '::1', '2026-12-28 11:13:52');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('31', '2', 'LOGIN', 'users', '2', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-28 11:14:44');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('32', '3', 'LOGIN', 'users', '3', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-28 11:20:22');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('33', '4', 'LOGIN', 'users', '4', NULL, '{\"role_code\":\"STAFF\"}', '::1', '2026-12-28 11:21:15');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('34', '5', 'LOGIN', 'users', '5', NULL, '{\"role_code\":\"LAB\"}', '::1', '2026-12-28 11:21:57');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('35', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-28 11:30:54');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('36', '5', 'LOGIN', 'users', '5', NULL, '{\"role_code\":\"LAB\"}', '::1', '2026-12-28 11:34:46');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('37', '3', 'LOGIN', 'users', '3', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-28 11:42:39');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('38', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-28 11:45:16');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('39', '5', 'LOGIN', 'users', '5', NULL, '{\"role_code\":\"LAB\"}', '::1', '2026-12-28 11:49:09');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('40', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-28 11:55:20');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('41', '3', 'LOGIN', 'users', '3', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-28 11:55:51');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('42', '4', 'LOGIN', 'users', '4', NULL, '{\"role_code\":\"STAFF\"}', '::1', '2026-12-28 11:56:29');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('43', '6', 'LOGIN', 'users', '6', NULL, '{\"role_code\":\"MRO\"}', '::1', '2026-12-28 11:57:54');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('44', '7', 'LOGIN', 'users', '7', NULL, '{\"role_code\":\"NURSE\"}', '::1', '2026-12-28 12:08:30');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('45', '8', 'LOGIN', 'users', '8', NULL, '{\"role_code\":\"RECEPTIONIST\"}', '::1', '2026-12-28 12:12:48');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('46', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-29 14:11:46');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('47', '3', 'LOGIN', 'users', '3', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-29 14:20:59');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('48', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-29 14:36:30');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('49', '3', 'LOGIN', 'users', '3', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-29 14:39:57');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('50', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-29 14:43:45');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('51', '1', 'USER_UPDATE', 'users', '8', '{\"id\":8,\"username\":\"hikma delwe\",\"email\":\"hikmadelwe@gmail.com\",\"password_hash\":\"$2y$10$P0Fr0I1bMbLBxB4SzW90Y.YGxU3BomH.iSzXQulQQFzHKOc9oGKDS\",\"role\":\"receptionist\",\"linked_doctor_id\":null,\"failed_attempts\":0,\"locked_until\":null,\"status\":\"active\",\"is_active\":1}', '{\"role\":\"receptionist\",\"is_active\":0}', '::1', '2026-12-29 14:47:57');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('52', '1', 'USER_STATUS_TOGGLE', 'users', '6', '{\"is_active\":1}', '{\"is_active\":0}', '::1', '2026-12-29 14:48:06');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('53', '1', 'USER_STATUS_TOGGLE', 'users', '6', '{\"is_active\":0}', '{\"is_active\":1}', '::1', '2026-12-29 14:48:13');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('54', '1', 'USER_STATUS_TOGGLE', 'users', '6', '{\"is_active\":1}', '{\"is_active\":0}', '::1', '2026-12-29 14:48:15');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('55', NULL, 'LOGIN_INACTIVE', 'users', '8', NULL, '{\"identifier\":\"hikmadelwe@gmail.com\"}', '::1', '2026-12-29 14:49:05');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('56', '3', 'LOGIN', 'users', '3', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-29 14:49:42');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('57', '3', 'PASSWORD_CHANGE', 'users', '3', NULL, NULL, '::1', '2026-12-29 14:50:01');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('58', '3', 'PASSWORD_CHANGE', 'users', '3', NULL, NULL, '::1', '2026-12-29 14:50:27');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('59', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-29 14:54:29');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('60', '1', 'USER_STATUS_TOGGLE', 'users', '8', '{\"is_active\":0}', '{\"is_active\":1}', '::1', '2026-12-29 14:55:31');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('61', '1', 'USER_STATUS_TOGGLE', 'users', '6', '{\"is_active\":0}', '{\"is_active\":1}', '::1', '2026-12-29 14:55:34');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('62', '1', 'PATIENT_PHOTO_UPLOAD', 'patients', '6', '{\"photo_path\":\"\"}', '{\"photo_path\":\"uploads\\/patients\\/patient_6_c370316bc387.jpg\"}', '::1', '2026-12-29 15:06:54');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('63', '2', 'LOGIN', 'users', '2', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-29 15:08:08');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('64', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-29 15:08:25');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('65', '1', 'PATIENT_PHOTO_DELETE', 'patients', '6', '{\"photo_path\":\"uploads\\/patients\\/patient_6_c370316bc387.jpg\"}', '{\"photo_path\":null}', '::1', '2026-12-29 15:11:19');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('66', '1', 'PATIENT_PHOTO_UPLOAD', 'patients', '6', '{\"photo_path\":\"\"}', '{\"photo_path\":\"uploads\\/patients\\/patient_6_906be097c529.jpg\"}', '::1', '2026-12-29 15:11:34');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('67', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-29 16:22:42');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('68', '1', 'DB_BACKUP_CREATE', 'backups', 'hpmrms_backup_20261229_142334_0dea95.sql', NULL, '{\"file\":\"hpmrms_backup_20261229_142334_0dea95.sql\",\"bytes\":46799}', '::1', '2026-12-29 16:23:34');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('69', '1', 'DB_BACKUP_DOWNLOAD', 'backups', 'hpmrms_backup_20261229_142334_0dea95.sql', NULL, '{\"file\":\"hpmrms_backup_20261229_142334_0dea95.sql\"}', '::1', '2026-12-29 16:25:40');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('70', '1', 'DB_BACKUP_CREATE', 'backups', 'hpmrms_backup_20261229_144006_70a4e3.sql', NULL, '{\"file\":\"hpmrms_backup_20261229_144006_70a4e3.sql\",\"bytes\":48088}', '::1', '2026-12-29 16:40:06');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('71', '1', 'DOCUMENT_UPLOAD', 'patient_documents', '1', NULL, '{\"patient_id\":6,\"doc_type\":\"lab_report\",\"title\":\"based\",\"mime\":\"application\\/pdf\"}', '::1', '2026-12-29 16:58:24');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('72', '1', 'DOCUMENT_DOWNLOAD', 'patient_documents', '1', NULL, '{\"patient_id\":6,\"file\":\"chapter1_web__2_.pdf\"}', '::1', '2026-12-29 16:58:39');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('73', '1', 'DOCUMENT_DOWNLOAD', 'patient_documents', '1', NULL, '{\"patient_id\":6,\"file\":\"chapter1_web__2_.pdf\"}', '::1', '2026-12-29 16:58:52');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('74', '1', 'IMAGING_ORDER_CREATE', 'imaging_orders', '1', NULL, '{\"patient_id\":6,\"imaging_type\":\"X-ray\",\"body_part\":\"Chest PA\"}', '::1', '2026-12-29 17:05:52');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('75', '1', 'IMAGING_ORDER_CREATE', 'imaging_orders', '2', NULL, '{\"patient_id\":6,\"imaging_type\":\"X-ray\",\"body_part\":\"cheast pa\"}', '::1', '2026-12-29 17:07:01');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('76', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 22:13:13');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('77', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 22:21:50');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('78', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 23:01:09');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('79', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 23:07:37');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('80', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 23:15:39');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('81', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 23:27:51');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('82', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 23:40:21');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('83', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 23:46:23');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('84', '3', 'LOGIN', 'users', '3', NULL, '{\"role_code\":\"DOCTOR\"}', '::1', '2026-12-30 23:58:55');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('85', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-30 23:59:53');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('86', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-31 00:04:15');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('87', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-31 09:01:13');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('88', '6', 'LOGIN', 'users', '6', NULL, '{\"role_code\":\"MRO\"}', '::1', '2026-12-31 09:05:54');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('89', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-31 09:14:33');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('90', '1', 'LOGIN', 'users', '1', NULL, '{\"role_code\":\"ADMIN\"}', '::1', '2026-12-31 09:17:50');
INSERT INTO `audit_logs` (`id`, `user_id`, `action_type`, `table_name`, `record_id`, `old_values_json`, `new_values_json`, `ip_address`, `created_at`) VALUES ('91', '1', 'DB_BACKUP_CREATE', 'backup_history', 'hpmrms_backup_20261231_074613_5bf073.sql', NULL, '{\"file\":\"hpmrms_backup_20261231_074613_5bf073.sql\",\"bytes\":60051,\"sha256\":\"9259d8d506c88d8170416c9f2137be8080602256fc36c040b5e5411e41d42eb9\"}', '::1', '2026-12-31 09:46:13');


-- TABLE: backup_history
DROP TABLE IF EXISTS `backup_history`;
CREATE TABLE `backup_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `file_name` varchar(255) NOT NULL,
  `storage_path` varchar(500) NOT NULL,
  `file_size_bytes` bigint(20) unsigned NOT NULL DEFAULT 0,
  `sha256_checksum` char(64) NOT NULL,
  `status` enum('SUCCESS','FAILED') NOT NULL DEFAULT 'SUCCESS',
  `initiated_by` int(11) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_bh_created` (`created_at`),
  KEY `fk_bh_user` (`initiated_by`),
  CONSTRAINT `fk_bh_user` FOREIGN KEY (`initiated_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `backup_history` (`id`, `file_name`, `storage_path`, `file_size_bytes`, `sha256_checksum`, `status`, `initiated_by`, `created_at`) VALUES ('1', 'hpmrms_backup_20261231_074613_5bf073.sql', 'C:\\xampp\\htdocs\\HPMRMS\\dashboard/../backups/hpmrms_backup_20261231_074613_5bf073.sql', '60051', '9259d8d506c88d8170416c9f2137be8080602256fc36c040b5e5411e41d42eb9', 'SUCCESS', '1', '2026-12-31 09:46:13');


-- TABLE: clinical_notes
DROP TABLE IF EXISTS `clinical_notes`;
CREATE TABLE `clinical_notes` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `author_id` int(11) DEFAULT NULL,
  `note_type` enum('nursing','progress','discharge') NOT NULL DEFAULT 'progress',
  `content` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notes_patient` (`patient_id`),
  CONSTRAINT `clinical_notes_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- TABLE: departments
DROP TABLE IF EXISTS `departments`;
CREATE TABLE `departments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `departments` (`id`, `name`, `description`) VALUES ('1', 'Cardiology', 'Heart and vascular care');
INSERT INTO `departments` (`id`, `name`, `description`) VALUES ('2', 'Neurology', 'Nervous system and brain care');
INSERT INTO `departments` (`id`, `name`, `description`) VALUES ('3', 'Pediatrics', 'Child healthcare');
INSERT INTO `departments` (`id`, `name`, `description`) VALUES ('4', 'Emergency', 'Emergency and trauma services');
INSERT INTO `departments` (`id`, `name`, `description`) VALUES ('5', 'Orthopedics', 'Bone and joint care');


-- TABLE: diagnoses
DROP TABLE IF EXISTS `diagnoses`;
CREATE TABLE `diagnoses` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `treatment_id` int(11) DEFAULT NULL,
  `code` varchar(32) DEFAULT NULL,
  `description` text NOT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_diag_patient` (`patient_id`),
  CONSTRAINT `diagnoses_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- TABLE: doctors
DROP TABLE IF EXISTS `doctors`;
CREATE TABLE `doctors` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `email` varchar(190) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `specialization` varchar(150) DEFAULT NULL,
  `department_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `department_id` (`department_id`),
  CONSTRAINT `doctors_ibfk_1` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `doctors` (`id`, `first_name`, `last_name`, `email`, `phone`, `specialization`, `department_id`) VALUES ('1', 'Mohammad', 'Karim', 'm.karim@hospital.example', '+880-171-2001', 'Interventional Cardiology', '1');
INSERT INTO `doctors` (`id`, `first_name`, `last_name`, `email`, `phone`, `specialization`, `department_id`) VALUES ('2', 'Rahim', 'Uddin', 'r.uddin@hospital.example', '+880-171-2002', 'Stroke Specialist', '2');
INSERT INTO `doctors` (`id`, `first_name`, `last_name`, `email`, `phone`, `specialization`, `department_id`) VALUES ('3', 'Nusrat', 'Jahan', 'n.jahan@hospital.example', '+880-171-2003', 'Pediatrician', '3');
INSERT INTO `doctors` (`id`, `first_name`, `last_name`, `email`, `phone`, `specialization`, `department_id`) VALUES ('4', 'Tanbir', 'Chowdhury', 't.chowdhury@hospital.example', '+880-171-2004', 'Orthopedic Surgeon', '5');


-- TABLE: imaging_orders
DROP TABLE IF EXISTS `imaging_orders`;
CREATE TABLE `imaging_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `doctor_id` int(11) DEFAULT NULL,
  `imaging_type` varchar(40) NOT NULL DEFAULT 'X-ray',
  `body_part` varchar(120) NOT NULL,
  `clinical_notes` text DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'PENDING',
  `report_findings` text DEFAULT NULL,
  `ordered_by` int(11) DEFAULT NULL,
  `reported_by` int(11) DEFAULT NULL,
  `ordered_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reported_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_patient_id` (`patient_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `imaging_orders` (`id`, `patient_id`, `doctor_id`, `imaging_type`, `body_part`, `clinical_notes`, `status`, `report_findings`, `ordered_by`, `reported_by`, `ordered_at`, `reported_at`) VALUES ('1', '6', NULL, 'X-ray', 'Chest PA', 'Cough', 'PENDING', NULL, '1', NULL, '2026-12-29 17:05:52', NULL);
INSERT INTO `imaging_orders` (`id`, `patient_id`, `doctor_id`, `imaging_type`, `body_part`, `clinical_notes`, `status`, `report_findings`, `ordered_by`, `reported_by`, `ordered_at`, `reported_at`) VALUES ('2', '6', '1', 'X-ray', 'cheast pa', 'Cough', 'PENDING', NULL, '1', NULL, '2026-12-29 17:07:01', NULL);


-- TABLE: lab_orders
DROP TABLE IF EXISTS `lab_orders`;
CREATE TABLE `lab_orders` (
  `order_id` bigint(20) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `doctor_id` int(11) DEFAULT NULL,
  `test_name` varchar(150) NOT NULL,
  `priority` enum('routine','urgent','stat') NOT NULL DEFAULT 'routine',
  `status` enum('ORDERED','SPECIMEN_COLLECTED','IN_PROGRESS','PENDING_VERIFICATION','VERIFIED','CANCELLED') NOT NULL DEFAULT 'ORDERED',
  `notes` text DEFAULT NULL,
  `ordered_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `entered_by` int(11) DEFAULT NULL,
  `verified_by` int(11) DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  PRIMARY KEY (`order_id`),
  KEY `idx_lab_patient` (`patient_id`),
  KEY `fk_lab_entered_by` (`entered_by`),
  KEY `fk_lab_verified_by` (`verified_by`),
  CONSTRAINT `fk_lab_entered_by` FOREIGN KEY (`entered_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_lab_verified_by` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `lab_orders_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_lab_two_person_verification` CHECK (`verified_by` is null or `entered_by` is null or `verified_by` <> `entered_by`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `lab_orders` (`order_id`, `patient_id`, `doctor_id`, `test_name`, `priority`, `status`, `notes`, `ordered_at`, `entered_by`, `verified_by`, `verified_at`) VALUES ('1', '3', NULL, 'CBC', 'routine', '', NULL, '2026-12-27 06:12:34', NULL, NULL, NULL);
INSERT INTO `lab_orders` (`order_id`, `patient_id`, `doctor_id`, `test_name`, `priority`, `status`, `notes`, `ordered_at`, `entered_by`, `verified_by`, `verified_at`) VALUES ('2', '4', NULL, 'lipid', 'routine', '', 'note', '2026-12-27 16:09:23', NULL, NULL, NULL);


-- TABLE: lab_results
DROP TABLE IF EXISTS `lab_results`;
CREATE TABLE `lab_results` (
  `result_id` bigint(20) NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) NOT NULL,
  `result_value` text NOT NULL,
  `reference_range` varchar(100) DEFAULT NULL,
  `abnormal_flag` enum('normal','high','low','critical') NOT NULL DEFAULT 'normal',
  `entered_by` int(11) NOT NULL,
  `entered_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `verified_by` int(11) DEFAULT NULL,
  `verified_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`result_id`),
  UNIQUE KEY `order_id` (`order_id`),
  CONSTRAINT `lab_results_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `lab_orders` (`order_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- TABLE: login_attempts
DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `identifier` varchar(190) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_login_ident_ip` (`identifier`,`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- TABLE: medications
DROP TABLE IF EXISTS `medications`;
CREATE TABLE `medications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('1', 'Aspirin', 'Pain reliever and antiplatelet (low-dose for cardioprotection)');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('2', 'Amoxicillin', 'Broad-spectrum antibiotic for bacterial infections');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('3', 'Lisinopril', 'ACE inhibitor for hypertension');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('4', 'Ibuprofen', 'NSAID for pain and inflammation');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('5', 'Paracetamol', 'Analgesic and antipyretic (acetaminophen)');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('6', 'Atorvastatin', 'Statin for cholesterol lowering');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('7', 'Metformin', 'First-line oral medication for type 2 diabetes');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('8', 'Omeprazole', 'Proton-pump inhibitor for acid-related disorders');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('9', 'Salbutamol', 'Short-acting bronchodilator for asthma/COPD');
INSERT INTO `medications` (`id`, `name`, `description`) VALUES ('10', 'Cetirizine', 'Second-generation antihistamine for allergy');


-- TABLE: mrn_sequences
DROP TABLE IF EXISTS `mrn_sequences`;
CREATE TABLE `mrn_sequences` (
  `seq_year` int(11) NOT NULL,
  `last_seq` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`seq_year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- TABLE: patient_allergies
DROP TABLE IF EXISTS `patient_allergies`;
CREATE TABLE `patient_allergies` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `allergen` varchar(150) NOT NULL,
  `severity` enum('mild','moderate','severe') NOT NULL DEFAULT 'moderate',
  `reaction` varchar(255) DEFAULT NULL,
  `recorded_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_allergies_patient` (`patient_id`),
  CONSTRAINT `patient_allergies_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- TABLE: patient_documents
DROP TABLE IF EXISTS `patient_documents`;
CREATE TABLE `patient_documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `doc_type` varchar(60) NOT NULL DEFAULT 'general',
  `title` varchar(200) NOT NULL,
  `stored_filename` varchar(255) NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `mime_type` varchar(100) NOT NULL,
  `file_size` int(10) unsigned NOT NULL DEFAULT 0,
  `uploaded_by` int(11) DEFAULT NULL,
  `uploaded_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_patient_id` (`patient_id`),
  KEY `idx_uploaded_at` (`uploaded_at`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `patient_documents` (`id`, `patient_id`, `doc_type`, `title`, `stored_filename`, `original_filename`, `mime_type`, `file_size`, `uploaded_by`, `uploaded_at`) VALUES ('1', '6', 'lab_report', 'based', 'doc_6_0684d3f8a65c42bb.pdf', 'chapter1 web (2).pdf', 'application/pdf', '2223701', '1', '2026-12-29 16:58:24');


-- TABLE: patient_merges
DROP TABLE IF EXISTS `patient_merges`;
CREATE TABLE `patient_merges` (
  `merge_id` bigint(20) NOT NULL AUTO_INCREMENT,
  `source_patient_id` int(11) NOT NULL,
  `target_patient_id` int(11) NOT NULL,
  `merged_by` int(11) DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `merged_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`merge_id`),
  KEY `idx_merge_src` (`source_patient_id`),
  KEY `idx_merge_tgt` (`target_patient_id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `patient_merges` (`merge_id`, `source_patient_id`, `target_patient_id`, `merged_by`, `reason`, `merged_at`) VALUES ('1', '6', '4', '6', 'Duplicate patient record merge', '2026-12-27 16:57:59');
INSERT INTO `patient_merges` (`merge_id`, `source_patient_id`, `target_patient_id`, `merged_by`, `reason`, `merged_at`) VALUES ('2', '5', '4', '6', 'Duplicate patient record merge', '2026-12-27 17:08:52');
INSERT INTO `patient_merges` (`merge_id`, `source_patient_id`, `target_patient_id`, `merged_by`, `reason`, `merged_at`) VALUES ('3', '2', '3', '6', 'final exam', '2026-12-27 17:10:03');


-- TABLE: patients
DROP TABLE IF EXISTS `patients`;
CREATE TABLE `patients` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `mrn` varchar(32) DEFAULT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `gender` enum('male','female','other') DEFAULT NULL,
  `birthdate` date DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `normalized_phone` varchar(20) DEFAULT NULL,
  `email` varchar(190) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `photo_path` varchar(255) DEFAULT NULL,
  `record_status` enum('ACTIVE','INACTIVE','DECEASED','MERGED','ARCHIVED') NOT NULL DEFAULT 'ACTIVE',
  `merged_into_patient_id` int(11) DEFAULT NULL,
  `estimated_age` int(10) unsigned DEFAULT NULL,
  `id_card_print_count` int(10) unsigned NOT NULL DEFAULT 0,
  `last_id_card_printed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mrn` (`mrn`),
  KEY `idx_patients_merged_into` (`merged_into_patient_id`),
  KEY `idx_patients_phone` (`phone`),
  KEY `idx_patients_record_status` (`record_status`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `patients` (`id`, `mrn`, `first_name`, `last_name`, `gender`, `birthdate`, `phone`, `normalized_phone`, `email`, `address`, `photo_path`, `record_status`, `merged_into_patient_id`, `estimated_age`, `id_card_print_count`, `last_id_card_printed_at`) VALUES ('1', 'HPM-2026-000001', 'chala', 'Gemeda', 'male', '1980-05-14', '+880-171-1001', NULL, 'chalaGemeda@gmail.com', 'House 12, Dhanmondi, Dhaka', NULL, 'ACTIVE', NULL, NULL, '0', NULL);
INSERT INTO `patients` (`id`, `mrn`, `first_name`, `last_name`, `gender`, `birthdate`, `phone`, `normalized_phone`, `email`, `address`, `photo_path`, `record_status`, `merged_into_patient_id`, `estimated_age`, `id_card_print_count`, `last_id_card_printed_at`) VALUES ('2', 'HPM-2026-000002', 'Fatema', 'Begum', 'female', '1992-11-02', '+880-171-1002', NULL, 'fatema.begum@example.com', 'Road 7, Uttara, Dhaka', NULL, 'MERGED', '3', NULL, '0', NULL);
INSERT INTO `patients` (`id`, `mrn`, `first_name`, `last_name`, `gender`, `birthdate`, `phone`, `normalized_phone`, `email`, `address`, `photo_path`, `record_status`, `merged_into_patient_id`, `estimated_age`, `id_card_print_count`, `last_id_card_printed_at`) VALUES ('3', 'HPM-2026-000003', 'Aster', 'Tesema', 'male', '2015-07-20', '+880-171-1003', NULL, 'AsterTesema@gmail.com', 'Sector 5, Mirpur, Dhaka', NULL, 'ACTIVE', NULL, NULL, '0', NULL);
INSERT INTO `patients` (`id`, `mrn`, `first_name`, `last_name`, `gender`, `birthdate`, `phone`, `normalized_phone`, `email`, `address`, `photo_path`, `record_status`, `merged_into_patient_id`, `estimated_age`, `id_card_print_count`, `last_id_card_printed_at`) VALUES ('4', 'HPM-2026-000004', 'sara', 'kasaye', 'female', '1975-03-30', '+880-171-1004', NULL, 'sarakasaye@gmail.com', 'House 8, Gulshan, Dhaka', NULL, 'ACTIVE', NULL, NULL, '0', NULL);
INSERT INTO `patients` (`id`, `mrn`, `first_name`, `last_name`, `gender`, `birthdate`, `phone`, `normalized_phone`, `email`, `address`, `photo_path`, `record_status`, `merged_into_patient_id`, `estimated_age`, `id_card_print_count`, `last_id_card_printed_at`) VALUES ('5', 'HPM-2026-000005', 'Tanvir', 'Ahmed', 'male', '1968-09-12', '+880-171-1005', NULL, 'tanvir.ahmed@example.com', 'Road 3, Chittagong', NULL, 'MERGED', '4', NULL, '0', NULL);
INSERT INTO `patients` (`id`, `mrn`, `first_name`, `last_name`, `gender`, `birthdate`, `phone`, `normalized_phone`, `email`, `address`, `photo_path`, `record_status`, `merged_into_patient_id`, `estimated_age`, `id_card_print_count`, `last_id_card_printed_at`) VALUES ('6', 'HPM-2026-000006', 'abel', 'Tefera', 'male', '1988-01-22', '+880-171-1006', NULL, 'abelTefera@gmail.com', 'House 45, Sylhet', 'uploads/patients/patient_6_906be097c529.jpg', 'ACTIVE', NULL, NULL, '0', NULL);


-- TABLE: prescriptions
DROP TABLE IF EXISTS `prescriptions`;
CREATE TABLE `prescriptions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `treatment_id` int(11) NOT NULL,
  `medication_id` int(11) NOT NULL,
  `dosage` varchar(100) NOT NULL,
  `frequency` varchar(100) NOT NULL,
  `duration_days` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `treatment_id` (`treatment_id`),
  KEY `medication_id` (`medication_id`),
  CONSTRAINT `prescriptions_ibfk_1` FOREIGN KEY (`treatment_id`) REFERENCES `treatments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `prescriptions_ibfk_2` FOREIGN KEY (`medication_id`) REFERENCES `medications` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `prescriptions` (`id`, `treatment_id`, `medication_id`, `dosage`, `frequency`, `duration_days`) VALUES ('1', '1', '3', '10 mg', 'once daily', '30');
INSERT INTO `prescriptions` (`id`, `treatment_id`, `medication_id`, `dosage`, `frequency`, `duration_days`) VALUES ('2', '2', '4', '400 mg', 'every 8 hours', '7');
INSERT INTO `prescriptions` (`id`, `treatment_id`, `medication_id`, `dosage`, `frequency`, `duration_days`) VALUES ('3', '3', '2', '250 mg', 'three times daily', '5');
INSERT INTO `prescriptions` (`id`, `treatment_id`, `medication_id`, `dosage`, `frequency`, `duration_days`) VALUES ('4', '4', '6', '20 mg', 'once daily', '90');
INSERT INTO `prescriptions` (`id`, `treatment_id`, `medication_id`, `dosage`, `frequency`, `duration_days`) VALUES ('5', '5', '1', '81 mg', 'once daily', '30');


-- TABLE: record_amendments
DROP TABLE IF EXISTS `record_amendments`;
CREATE TABLE `record_amendments` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `record_type` varchar(50) NOT NULL,
  `record_id` varchar(50) NOT NULL,
  `reason` text NOT NULL,
  `status` enum('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `requested_by` int(11) DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_amend_patient` (`patient_id`),
  CONSTRAINT `record_amendments_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- TABLE: rooms
DROP TABLE IF EXISTS `rooms`;
CREATE TABLE `rooms` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `room_number` varchar(20) NOT NULL,
  `type` enum('General','Private','ICU','Emergency','Maternity') DEFAULT NULL,
  `status` enum('available','occupied','maintenance') NOT NULL DEFAULT 'available',
  PRIMARY KEY (`id`),
  UNIQUE KEY `room_number` (`room_number`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('1', '101', 'General', 'available');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('2', '102', 'Private', 'occupied');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('3', 'ICU-1', 'ICU', 'available');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('4', 'ER-1', 'Emergency', 'available');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('5', '201', 'Maternity', 'occupied');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('6', 'Ward-1', 'General', 'available');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('7', 'Cabin-1', 'Private', 'available');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('8', 'VIP-1', 'Private', 'available');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('9', 'CCU-1', 'ICU', 'available');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('10', 'Labour-1', 'Maternity', 'available');
INSERT INTO `rooms` (`id`, `room_number`, `type`, `status`) VALUES ('11', 'Ward-2', 'General', 'available');


-- TABLE: treatment_amendments
DROP TABLE IF EXISTS `treatment_amendments`;
CREATE TABLE `treatment_amendments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `treatment_id` int(11) NOT NULL,
  `version_no` int(11) NOT NULL DEFAULT 1,
  `old_snapshot` longtext DEFAULT NULL,
  `new_snapshot` longtext DEFAULT NULL,
  `amendment_reason` varchar(500) NOT NULL,
  `amended_by` int(11) DEFAULT NULL,
  `amended_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_treatment_id` (`treatment_id`),
  KEY `idx_amended_at` (`amended_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- TABLE: treatment_versions
DROP TABLE IF EXISTS `treatment_versions`;
CREATE TABLE `treatment_versions` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `treatment_id` int(11) NOT NULL,
  `version_number` int(11) NOT NULL,
  `patient_id` int(11) NOT NULL,
  `doctor_id` int(11) DEFAULT NULL,
  `appointment_id` int(11) DEFAULT NULL,
  `treatment_date` date NOT NULL,
  `diagnosis` text DEFAULT NULL,
  `change_reason` varchar(255) DEFAULT NULL,
  `changed_by_user_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_treatment_version` (`treatment_id`,`version_number`),
  KEY `idx_tv_treatment` (`treatment_id`),
  KEY `idx_tv_patient` (`patient_id`),
  CONSTRAINT `fk_tv_treatment` FOREIGN KEY (`treatment_id`) REFERENCES `treatments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `treatment_versions` (`id`, `treatment_id`, `version_number`, `patient_id`, `doctor_id`, `appointment_id`, `treatment_date`, `diagnosis`, `change_reason`, `changed_by_user_id`, `created_at`) VALUES ('1', '5', '1', '6', '1', '5', '2025-05-12', 'Chest pain - atypical, further tests ordered 123 yabets aman', 'Baseline snapshot', '2', '2026-12-27 04:36:35');
INSERT INTO `treatment_versions` (`id`, `treatment_id`, `version_number`, `patient_id`, `doctor_id`, `appointment_id`, `treatment_date`, `diagnosis`, `change_reason`, `changed_by_user_id`, `created_at`) VALUES ('2', '5', '2', '6', '1', '5', '2025-05-12', 'Chest pain - atypical, further tests ordered 123 yabets aman tibeso', 'Updated treatment', '2', '2026-12-27 04:36:35');


-- TABLE: treatments
DROP TABLE IF EXISTS `treatments`;
CREATE TABLE `treatments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `doctor_id` int(11) DEFAULT NULL,
  `appointment_id` int(11) DEFAULT NULL,
  `diagnosis` text DEFAULT NULL,
  `treatment_date` date NOT NULL,
  PRIMARY KEY (`id`),
  KEY `patient_id` (`patient_id`),
  KEY `doctor_id` (`doctor_id`),
  KEY `appointment_id` (`appointment_id`),
  CONSTRAINT `treatments_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE,
  CONSTRAINT `treatments_ibfk_2` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`id`) ON DELETE SET NULL,
  CONSTRAINT `treatments_ibfk_3` FOREIGN KEY (`appointment_id`) REFERENCES `appointments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `treatments` (`id`, `patient_id`, `doctor_id`, `appointment_id`, `diagnosis`, `treatment_date`) VALUES ('1', '1', '1', '1', 'Essential hypertension', '2025-02-15');
INSERT INTO `treatments` (`id`, `patient_id`, `doctor_id`, `appointment_id`, `diagnosis`, `treatment_date`) VALUES ('2', '3', '4', '2', 'Meniscal tear, right knee', '2025-02-18');
INSERT INTO `treatments` (`id`, `patient_id`, `doctor_id`, `appointment_id`, `diagnosis`, `treatment_date`) VALUES ('3', '3', '3', '3', 'Routine vaccination and check-up', '2025-03-05');
INSERT INTO `treatments` (`id`, `patient_id`, `doctor_id`, `appointment_id`, `diagnosis`, `treatment_date`) VALUES ('4', '4', '1', NULL, 'Hyperlipidemia management', '2025-01-25');
INSERT INTO `treatments` (`id`, `patient_id`, `doctor_id`, `appointment_id`, `diagnosis`, `treatment_date`) VALUES ('5', '4', '1', '5', 'Chest pain - atypical, further tests ordered 123 yabets aman tibeso', '2025-05-12');


-- TABLE: users
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(120) NOT NULL,
  `email` varchar(190) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('ADMIN','RECEPTIONIST','DOCTOR','NURSE','LAB_TECH','MRO') NOT NULL,
  `linked_doctor_id` int(11) DEFAULT NULL,
  `failed_attempts` int(11) NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `failed_login_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `password_changed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `linked_doctor_id` (`linked_doctor_id`),
  CONSTRAINT `users_ibfk_1` FOREIGN KEY (`linked_doctor_id`) REFERENCES `doctors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `linked_doctor_id`, `failed_attempts`, `locked_until`, `status`, `is_active`, `must_change_password`, `failed_login_attempts`, `password_changed_at`) VALUES ('1', 'yabets aman', 'yabetsaman2512@gmail.com', '$2y$10$xrOBeS5/Tn8I/111i71ktOn/zjxojzzpgfE9rUDNJcHaGf1n3tYea', 'ADMIN', NULL, '0', NULL, 'active', '1', '0', '0', NULL);
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `linked_doctor_id`, `failed_attempts`, `locked_until`, `status`, `is_active`, `must_change_password`, `failed_login_attempts`, `password_changed_at`) VALUES ('2', 'muluneh chala', 'mulunehchala@gmail.com', '$2y$10$zsOculQBEtZnTHkLdF.YEelO26MTb3KYrFFwrjb9c.Oyk8TkGDUoS', 'DOCTOR', '1', '0', NULL, 'active', '1', '0', '0', NULL);
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `linked_doctor_id`, `failed_attempts`, `locked_until`, `status`, `is_active`, `must_change_password`, `failed_login_attempts`, `password_changed_at`) VALUES ('3', 'abreham debale', 'abrehamdebale@gmail.com', '$2y$10$ViH1.hgXnihiYfX3b7aa..H1NmrguNcOsn1gmCMmLOsMQ7aRp/Kta', 'DOCTOR', '2', '0', NULL, 'active', '1', '0', '0', NULL);
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `linked_doctor_id`, `failed_attempts`, `locked_until`, `status`, `is_active`, `must_change_password`, `failed_login_attempts`, `password_changed_at`) VALUES ('4', 'dawit demise', 'dawitdemise@gmail.com', '$2y$10$MHzLzHun/QQHaHjCBWhiquT5PkvodO8WM/IYdkbu8DXEC5C2HbGd2', '', NULL, '0', NULL, 'active', '1', '0', '0', NULL);
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `linked_doctor_id`, `failed_attempts`, `locked_until`, `status`, `is_active`, `must_change_password`, `failed_login_attempts`, `password_changed_at`) VALUES ('5', 'yisihak kasa', 'yisihakkasa@gmail.com', '$2y$10$e9FpQoOPgEZEuBXh4OuvsuQM3kW4czcD49JVfsypSEIRlR3K/Vsb.', '', NULL, '0', NULL, 'active', '1', '0', '0', NULL);
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `linked_doctor_id`, `failed_attempts`, `locked_until`, `status`, `is_active`, `must_change_password`, `failed_login_attempts`, `password_changed_at`) VALUES ('6', 'borif gido', 'borifgido@gmail.com', '$2y$10$jC5I0TKBEfIuMaBerYhRredtIL1gHAaLRv/B1xZ5i8qwknLvmi6vq', 'MRO', NULL, '0', NULL, 'active', '1', '0', '0', NULL);
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `linked_doctor_id`, `failed_attempts`, `locked_until`, `status`, `is_active`, `must_change_password`, `failed_login_attempts`, `password_changed_at`) VALUES ('7', 'yael adamu', 'yaeladamu@gmail.com', '$2y$10$PZlJPZFzskfoLxQVxSurDesPBiIFHAX83y5GQheF89ncUti99LbkC', 'NURSE', NULL, '0', NULL, 'active', '1', '0', '0', NULL);
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `linked_doctor_id`, `failed_attempts`, `locked_until`, `status`, `is_active`, `must_change_password`, `failed_login_attempts`, `password_changed_at`) VALUES ('8', 'hikma delwe', 'hikmadelwe@gmail.com', '$2y$10$P0Fr0I1bMbLBxB4SzW90Y.YGxU3BomH.iSzXQulQQFzHKOc9oGKDS', 'RECEPTIONIST', NULL, '0', NULL, 'active', '1', '0', '0', NULL);


-- TABLE: vital_signs
DROP TABLE IF EXISTS `vital_signs`;
CREATE TABLE `vital_signs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `patient_id` int(11) NOT NULL,
  `recorded_by` int(11) DEFAULT NULL,
  `temperature_c` decimal(4,1) DEFAULT NULL,
  `blood_pressure` varchar(20) DEFAULT NULL,
  `heart_rate` int(11) DEFAULT NULL,
  `respiratory_rate` int(11) DEFAULT NULL,
  `spo2` int(11) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `recorded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_vitals_patient` (`patient_id`),
  CONSTRAINT `vital_signs_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


SET FOREIGN_KEY_CHECKS=1;
-- END OF HPMRMS DATABASE BACKUP
