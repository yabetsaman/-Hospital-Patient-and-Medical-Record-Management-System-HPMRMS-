# Hospital Patient and Medical Record Management System (HPMRMS)

A role-based Hospital Patient and Medical Record Management System built with PHP (PDO) and MySQL/InnoDB, extended with 6-role RBAC, schema-safe duplicate patient merging, two-person lab order verification, audit logging, and CSV reporting.

## Key Features
- **6-Role RBAC:** `ADMIN`, `DOCTOR`, `NURSE`, `LAB`, `MRO`, and `RECEPTIONIST` dashboards and access controls.
- **Duplicate Patient Merging:** Schema-agnostic merge workflow with `record_status`, `merged_into_patient_id`, and `patient_merges` (`utf8mb4`) tracking.
- **Lab Order Verification:** Two-person workflow for entering and verifying laboratory orders.
- **Audit Trails & Reporting:** `PATIENT_MERGE` and system audit logs (`audit-logs.php`) plus CSV export (`reports.php`).
- **Clinical & Facility Operations:** Patients, appointments, treatments, prescriptions, vitals, and admissions.

## Tech Stack
- Backend: PHP (PDO, prepared statements)
- Database: MySQL / InnoDB (`utf8mb4`)
- Frontend: Tailwind CSS, JavaScript
- Local Environment: XAMPP (Apache, MySQL)

## Local Setup (XAMPP)
1. Clone the repository into `C:\xampp\htdocs\HPMRMS`.
2. Create database `hospital_management` in phpMyAdmin / MySQL.
3. Import `sql/schema.sql` and apply `sql/upgrade_hpmrms_srs.sql`.
4. Verify DB configuration in `config/` and open `http://localhost/HPMRMS`.

## Author
- **Yabets Aman Tibeso** — GitHub: [@yabetsaman](https://github.com/yabetsaman)

## Acknowledgments & Base Reference
This project builds upon an open-source Hospital Management System base by **Md. Mahedi Zaman Zaber** (`zaber-dev`), extended for HPMRMS SRS requirements, RBAC, patient merging, lab verification, and audit logging.
