SET NAMES utf8mb4;
SET time_zone = '+03:00';

CREATE TABLE IF NOT EXISTS roles (
  role_id TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role_code VARCHAR(30) NOT NULL UNIQUE,
  role_name VARCHAR(80) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO roles (role_code, role_name) VALUES
  ('ADMIN', 'System Administrator'),
  ('RECEPTIONIST', 'Receptionist / Registrar'),
  ('DOCTOR', 'Doctor'),
  ('NURSE', 'Nurse'),
  ('LAB_TECH', 'Laboratory Personnel'),
  ('MRO', 'Medical Records Officer');

CREATE TABLE IF NOT EXISTS mrn_sequences (
  seq_year SMALLINT UNSIGNED PRIMARY KEY,
  last_seq INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vital_signs (
  vital_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  appointment_id INT NULL,
  recorded_by INT NOT NULL,
  temp_c DECIMAL(4,1) NULL,
  systolic_bp SMALLINT UNSIGNED NULL,
  diastolic_bp SMALLINT UNSIGNED NULL,
  pulse_bpm SMALLINT UNSIGNED NULL,
  resp_rate SMALLINT UNSIGNED NULL,
  spo2 DECIMAL(4,1) NULL,
  weight_kg DECIMAL(5,2) NULL,
  height_cm DECIMAL(5,2) NULL,
  bmi DECIMAL(4,1) NULL,
  recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_vs_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_vs_appt FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE RESTRICT,
  CONSTRAINT fk_vs_user FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS patient_allergies (
  allergy_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  allergen VARCHAR(120) NOT NULL,
  reaction_type VARCHAR(120) NULL,
  severity ENUM('MILD','MODERATE','SEVERE','LIFE_THREATENING') NOT NULL DEFAULT 'MODERATE',
  recorded_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_allergy_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_allergy_user FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clinical_notes (
  note_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  appointment_id INT NULL,
  doctor_id INT NOT NULL,
  subjective TEXT NOT NULL,
  objective TEXT NOT NULL,
  assessment TEXT NOT NULL,
  plan TEXT NOT NULL,
  note_status ENUM('DRAFT','FINALIZED') NOT NULL DEFAULT 'DRAFT',
  is_locked TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finalized_at DATETIME NULL,
  CONSTRAINT fk_cn_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cn_appt FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cn_doctor FOREIGN KEY (doctor_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS diagnoses (
  diagnosis_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  appointment_id INT NULL,
  icd10_code VARCHAR(12) NOT NULL,
  description VARCHAR(255) NOT NULL,
  diagnosis_type ENUM('PRIMARY','SECONDARY') NOT NULL DEFAULT 'PRIMARY',
  diagnosed_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_diag_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_diag_doctor FOREIGN KEY (diagnosed_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lab_orders (
  order_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  appointment_id INT NULL,
  ordered_by INT NOT NULL,
  test_code VARCHAR(30) NOT NULL,
  test_name VARCHAR(150) NOT NULL,
  priority ENUM('ROUTINE','STAT') NOT NULL DEFAULT 'ROUTINE',
  status ENUM('ORDERED','SAMPLE_COLLECTED','RESULT_ENTERED','VERIFIED','CANCELLED') NOT NULL DEFAULT 'ORDERED',
  ordered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_lo_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_lo_doctor FOREIGN KEY (ordered_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lab_results (
  result_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL UNIQUE,
  result_value VARCHAR(255) NOT NULL,
  unit VARCHAR(30) NULL,
  reference_range VARCHAR(80) NULL,
  abnormal_flag ENUM('NORMAL','LOW','HIGH','CRITICAL') NOT NULL DEFAULT 'NORMAL',
  entered_by INT NOT NULL,
  entered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  verified_by INT NULL,
  verified_at DATETIME NULL,
  CONSTRAINT fk_lr_order FOREIGN KEY (order_id) REFERENCES lab_orders(order_id) ON DELETE RESTRICT,
  CONSTRAINT fk_lr_entered FOREIGN KEY (entered_by) REFERENCES users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_lr_verified FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS record_amendments (
  amendment_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  target_table ENUM('clinical_notes','prescriptions','diagnoses') NOT NULL,
  target_record_id BIGINT UNSIGNED NOT NULL,
  patient_id INT NOT NULL,
  amendment_reason VARCHAR(255) NOT NULL,
  amended_content TEXT NOT NULL,
  amended_by INT NOT NULL,
  amended_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ra_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_ra_user FOREIGN KEY (amended_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS patient_merges (
  merge_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_patient_id INT NOT NULL,
  target_patient_id INT NOT NULL,
  merged_by INT NOT NULL,
  merged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pm_src FOREIGN KEY (source_patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_pm_tgt FOREIGN KEY (target_patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_pm_user FOREIGN KEY (merged_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
  log_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  action_type VARCHAR(30) NOT NULL,
  table_name VARCHAR(60) NOT NULL,
  record_id VARCHAR(40) NULL,
  old_values_json JSON NULL,
  new_values_json JSON NULL,
  ip_address VARCHAR(45) NOT NULL DEFAULT '127.0.0.1',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_action (action_type),
  INDEX idx_audit_table (table_name),
  INDEX idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS backup_history (
  backup_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  filename VARCHAR(255) NOT NULL,
  file_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sha256_checksum CHAR(64) NULL,
  status ENUM('SUCCESS','FAILED') NOT NULL DEFAULT 'SUCCESS',
  triggered_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_bh_user FOREIGN KEY (triggered_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //
CREATE TRIGGER trg_clinical_notes_no_update
BEFORE UPDATE ON clinical_notes
FOR EACH ROW
BEGIN
  IF OLD.is_locked = 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Locked clinical note cannot be updated; use record_amendments';
  END IF;
END//

CREATE TRIGGER trg_clinical_notes_no_delete
BEFORE DELETE ON clinical_notes
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hard delete is prohibited on clinical_notes';
END//

CREATE TRIGGER trg_audit_logs_no_update
BEFORE UPDATE ON audit_logs
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is immutable';
END//

CREATE TRIGGER trg_audit_logs_no_delete
BEFORE DELETE ON audit_logs
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs cannot be deleted';
END//
DELIMITER ;
