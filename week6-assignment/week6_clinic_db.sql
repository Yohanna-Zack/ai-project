CREATE DATABASE IF NOT EXISTS week6_clinic_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE week6_clinic_db;

CREATE TABLE IF NOT EXISTS patients (
    patient_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id VARCHAR(50) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    date_of_birth DATE NOT NULL,
    email VARCHAR(254) NOT NULL,
    patient_type VARCHAR(20) NOT NULL,
    PRIMARY KEY (patient_id),
    UNIQUE KEY uq_patients_student_id (student_id)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
