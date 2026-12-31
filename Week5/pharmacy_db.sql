-- =====================================================
-- Pharmacy Database Schema
-- Database name: pharmacy_db
-- This script creates the required tables for a pharmacy system.
-- It is written in MySQL syntax and is ready to import in phpMyAdmin.
-- =====================================================

-- Create the database if it does not already exist
CREATE DATABASE IF NOT EXISTS pharmacy_db;

-- Select the database to use
USE pharmacy_db;

-- -----------------------------------------------------
-- 1) categories table
-- Stores product categories such as antibiotics, pain relievers, etc.
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE,
    description TEXT NULL,
    CONSTRAINT chk_categories_name CHECK (CHAR_LENGTH(TRIM(name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------
-- 2) medications table
-- Stores medications and links each one to a category.
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS medications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    brand VARCHAR(100) NULL,
    price DECIMAL(10,2) UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_medications_category
        FOREIGN KEY (category_id)
        REFERENCES categories(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT chk_medications_name CHECK (CHAR_LENGTH(TRIM(name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------
-- 3) stocks table
-- Stores stock batches for each medication.
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS stocks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    medication_id INT NOT NULL,
    batch_number VARCHAR(50) NOT NULL UNIQUE,
    quantity INT UNSIGNED NOT NULL DEFAULT 0,
    expiry_date DATE NOT NULL,
    CONSTRAINT fk_stocks_medication
        FOREIGN KEY (medication_id)
        REFERENCES medications(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Notes:
-- - RESTRICT prevents deletion of a parent row if child rows exist.
-- - CASCADE updates child rows automatically when the parent key changes.
-- - This structure is compatible with phpMyAdmin import.
-- =====================================================
