-- =====================================================
-- School Clinic Management Portal Database Schema
-- This SQL script creates the database tables based on the ER diagram.
-- It is written in MySQL syntax and can be imported into phpMyAdmin.
-- =====================================================

-- Create the database if it does not already exist
CREATE DATABASE IF NOT EXISTS school_clinic_db;

-- Use the created database
USE school_clinic_db;

-- -----------------------------------------------------
-- 1) patients table
-- Stores basic information about patients visiting the clinic.
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS patients (
    patient_id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(150) NOT NULL,
    gender VARCHAR(20) NULL,
    date_of_birth DATE NULL,
    phone VARCHAR(20) NULL,
    email VARCHAR(100) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- -----------------------------------------------------
-- 2) staff table
-- Stores clinic staff information such as doctors and nurses.
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS staff (
    staff_id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(150) NOT NULL,
    role VARCHAR(50) NOT NULL,
    phone VARCHAR(20) NULL,
    email VARCHAR(100) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- -----------------------------------------------------
-- 3) appointments table
-- Stores appointments booked by patients with clinic staff.
-- One patient can have many appointments, and one staff member can manage many appointments.
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS appointments (
    appointment_id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    staff_id INT NOT NULL,
    appointment_date DATETIME NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'Scheduled',
    notes TEXT NULL,
    CONSTRAINT fk_appointments_patient
        FOREIGN KEY (patient_id)
        REFERENCES patients(patient_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_appointments_staff
        FOREIGN KEY (staff_id)
        REFERENCES staff(staff_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- -----------------------------------------------------
-- 4) medical_records table
-- Stores medical records created for each patient and appointment.
-- One patient can have many records, and each appointment can generate one record.
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS medical_records (
    record_id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    appointment_id INT NOT NULL,
    diagnosis TEXT NULL,
    treatment TEXT NULL,
    record_date DATE NOT NULL,
    CONSTRAINT fk_medical_records_patient
        FOREIGN KEY (patient_id)
        REFERENCES patients(patient_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_medical_records_appointment
        FOREIGN KEY (appointment_id)
        REFERENCES appointments(appointment_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- =====================================================
-- Notes:
-- - The relationships reflect the ER diagram:
--   patients -> appointments (one-to-many)
--   staff -> appointments (one-to-many)
--   patients -> medical_records (one-to-many)
--   appointments -> medical_records (one-to-one)
-- =====================================================
