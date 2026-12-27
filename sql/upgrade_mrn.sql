ALTER TABLE patients
  ADD COLUMN mrn VARCHAR(32) NULL UNIQUE AFTER id,
  ADD COLUMN normalized_phone VARCHAR(20) NULL AFTER phone,
  ADD INDEX idx_patients_name_dob (last_name, first_name, birthdate),
  ADD INDEX idx_patients_norm_phone (normalized_phone);

CREATE TABLE IF NOT EXISTS patient_merges (
  id INT AUTO_INCREMENT PRIMARY KEY,
  primary_patient_id INT NOT NULL,
  duplicate_patient_id INT NOT NULL,
  merged_by_user_id INT NOT NULL,
  reason VARCHAR(255) NULL,
  merged_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_merge_primary FOREIGN KEY (primary_patient_id) REFERENCES patients(id),
  CONSTRAINT fk_merge_duplicate FOREIGN KEY (duplicate_patient_id) REFERENCES patients(id)
);
