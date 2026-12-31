<?php
require_once __DIR__ . '/db_connect.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: register_patient.php');
    exit;
}

$full_name = trim($_POST['full_name'] ?? '');
$gender = trim($_POST['gender'] ?? '');
$date_of_birth = trim($_POST['date_of_birth'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$email = trim($_POST['email'] ?? '');

$errors = [];

if ($full_name === '') {
    $errors[] = 'Full Name is required.';
}

if ($date_of_birth === '') {
    $errors[] = 'Date of Birth is required.';
}

if ($email === '') {
    $errors[] = 'Email is required.';
} elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Please enter a valid email address.';
}

if (!empty($errors)) {
    $params = [
        'status' => 'error',
        'message' => implode(' ', $errors)
    ];

    header('Location: register_patient.php?' . http_build_query($params));
    exit;
}

try {
    $stmt = $pdo->prepare(
        "INSERT INTO patients (full_name, gender, date_of_birth, phone, email)
            VALUES (:full_name, :gender, :date_of_birth, :phone, :email)"
    );

    $stmt->execute([
        ':full_name' => $full_name,
        ':gender' => $gender,
        ':date_of_birth' => $date_of_birth,
        ':phone' => $phone,
        ':email' => $email
    ]);

    header('Location: register_patient.php?status=success');
    exit;
} catch (PDOException $e) {
    $params = [
        'status' => 'error',
        'message' => 'Registration failed. Please try again later.'
    ];

    header('Location: register_patient.php?' . http_build_query($params));
    exit;
}
