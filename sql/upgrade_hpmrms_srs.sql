USE hospital_management;

-- 1. MRN sequence table (supports atomic MRN generation without collisions)
CREATE TABLE IF NOT EXISTS mrn_sequences (
  seq_year INT PRIMARY KEY,
  last_seq INT NOT NULL DEFAULT 0
);

-- 2. Audit logs table (required by rbac.php audit_log() and SRS SR-046..049)
CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  action_type VARCHAR(50) NOT NULL,
  table_name VARCHAR(100) NOT NULL,
  record_id VARCHAR(100) NULL,
  old_values_json LONGTEXT NULL,
  new_values_json LONGTEXT NULL,
  ip_address VARCHAR(45) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_user (user_id),
  INDEX idx_audit_table_rec (table_name, record_id),
  INDEX idx_audit_created (created_at)
);

-- 3. Patient merge tracking & safe record status columns
CREATE TABLE IF NOT EXISTS patient_merges (
  merge_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  source_patient_id INT NOT NULL,
  target_patient_id INT NOT NULL,
  merged_by INT NULL,
  reason TEXT NULL,
  merged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_merge_src (source_patient_id),
  INDEX idx_merge_tgt (target_patient_id)
);

-- 4. Nursing & clinical support tables (referenced by adbms_service.php merge_patients_atomic)
CREATE TABLE IF NOT EXISTS vital_signs (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  recorded_by INT NULL,
  temperature_c DECIMAL(4,1) NULL,
  blood_pressure VARCHAR(20) NULL,
  heart_rate INT NULL,
  respiratory_rate INT NULL,
  spo2 INT NULL,
  notes TEXT NULL,
  recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_vitals_patient (patient_id),
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS patient_allergies (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  allergen VARCHAR(150) NOT NULL,
  severity ENUM('mild','moderate','severe') NOT NULL DEFAULT 'moderate',
  reaction VARCHAR(255) NULL,
  recorded_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_allergies_patient (patient_id),
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS clinical_notes (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  author_id INT NULL,
  note_type ENUM('nursing','progress','discharge') NOT NULL DEFAULT 'progress',
  content TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notes_patient (patient_id),
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS diagnoses (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  treatment_id INT NULL,
  code VARCHAR(32) NULL,
  description TEXT NOT NULL,
  created_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_diag_patient (patient_id),
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS record_amendments (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  record_type VARCHAR(50) NOT NULL,
  record_id VARCHAR(50) NOT NULL,
  reason TEXT NOT NULL,
  status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  requested_by INT NULL,
  reviewed_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_amend_patient (patient_id),
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

-- 5. Laboratory orders & results (supports verify_lab_result() two-person rule)
CREATE TABLE IF NOT EXISTS lab_orders (
  order_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  patient_id INT NOT NULL,
  doctor_id INT NULL,
  test_name VARCHAR(150) NOT NULL,
  priority ENUM('routine','urgent','stat') NOT NULL DEFAULT 'routine',
  status ENUM('ORDERED','COLLECTED','ENTERED','VERIFIED','CANCELLED') NOT NULL DEFAULT 'ORDERED',
  notes TEXT NULL,
  ordered_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_lab_patient (patient_id),
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS lab_results (
  result_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT NOT NULL UNIQUE,
  result_value TEXT NOT NULL,
  reference_range VARCHAR(100) NULL,
  abnormal_flag ENUM('normal','high','low','critical') NOT NULL DEFAULT 'normal',
  entered_by INT NOT NULL,
  entered_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  verified_by INT NULL,
  verified_at TIMESTAMP NULL,
  FOREIGN KEY (order_id) REFERENCES lab_orders(order_id) ON DELETE CASCADE
);