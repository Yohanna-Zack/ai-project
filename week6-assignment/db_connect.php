<?php
$host = 'localhost';
$db   = 'week6_clinic_db';
$user = 'root';
$pass = ''; // Leave blank for XAMPP. Use 'root' if you are on MAMP.
$charset = 'utf8mb4';

// Data Source Name configuration
$dsn = "mysql:host=$host;dbname=$db;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // Throw exceptions on SQL errors
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // Retrieve rows as associative arrays
    PDO::ATTR_EMULATE_PREPARES   => false,                  // Use native SQL prepared statements
];

try {
    // Instantiate PDO instance
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (PDOException $e) {
    // Stop script execution and print a clean error message
    die("Database Connection Failed: " . $e->getMessage());
}
