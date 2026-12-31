<?php
declare(strict_types=1);

session_start();

function redirectWithMessage(string $message, string $type): never
{
    $_SESSION['flash_message'] = $message;
    $_SESSION['flash_type'] = $type;

    header('Location: register_patient.php', true, 303);
    exit;
}

// Opening this handler directly should return users to the registration form.
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Location: register_patient.php', true, 303);
    exit;
}

// Only accept POST requests for registration.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

// Validate the CSRF token.
$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === '' ||
    !hash_equals($sessionToken, $submittedToken)
) {
    redirectWithMessage(
        'Your session may have expired. Please try again.',
        'danger'
    );
}

// Read and normalize input.
$studentId = trim((string)($_POST['student_id'] ?? ''));
$firstName = trim((string)($_POST['first_name'] ?? ''));
$lastName = trim((string)($_POST['last_name'] ?? ''));
$dateOfBirth = trim((string)($_POST['date_of_birth'] ?? ''));
$email = trim((string)($_POST['email'] ?? ''));
$patientType = trim((string)($_POST['patient_type'] ?? ''));

// Required-field validation.
if (
    $studentId === '' ||
    $firstName === '' ||
    $lastName === '' ||
    $dateOfBirth === '' ||
    $email === ''
) {
    redirectWithMessage(
        'Please complete all required fields.',
        'danger'
    );
}

// Enforce the expected field lengths.
if (
    strlen($studentId) > 50 ||
    strlen($firstName) > 100 ||
    strlen($lastName) > 100 ||
    strlen($email) > 254
) {
    redirectWithMessage(
        'One or more fields exceed the permitted length.',
        'danger'
    );
}

// Validate email format.
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    redirectWithMessage(
        'Please enter a valid email address.',
        'danger'
    );
}

// Only accept the three supported patient categories.
$allowedTypes = ['Student', 'Teacher', 'Staff'];

if (!in_array($patientType, $allowedTypes, true)) {
    redirectWithMessage(
        'Please select a valid patient type.',
        'danger'
    );
}

// Validate date format and reject future dates.
$date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth);
$dateErrors = DateTimeImmutable::getLastErrors();

$dateIsValid = $date !== false
    && $date->format('Y-m-d') === $dateOfBirth
    && ($dateErrors === false ||
        ($dateErrors['warning_count'] === 0 &&
         $dateErrors['error_count'] === 0));

if (
    !$dateIsValid ||
    $dateOfBirth > date('Y-m-d')
) {
    redirectWithMessage(
        'Please enter a valid date of birth that is not in the future.',
        'danger'
    );
}

// Insert the patient using PDO prepared statements.
try {
    require_once __DIR__ . '/db_connect.php';

    $sql = "
        INSERT INTO patients
            (student_id, first_name, last_name, date_of_birth, email, patient_type)
        VALUES
            (:student_id, :first_name, :last_name, :date_of_birth, :email, :patient_type)
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        'student_id'   => $studentId,
        'first_name'   => $firstName,
        'last_name'    => $lastName,
        'date_of_birth'=> $dateOfBirth,
        'email'        => $email,
        'patient_type' => $patientType,
    ]);

    // Rotate the CSRF token after successful registration.
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    redirectWithMessage(
        'Patient registered successfully.',
        'success'
    );

} catch (PDOException $e) {
    error_log('Patient registration database error: ' . $e->getMessage());

    // SQLSTATE 23000 commonly represents a constraint violation.
    if ($e->getCode() === '23000') {
        redirectWithMessage(
            'Registration failed. The patient number may already exist, or a database constraint was violated.',
            'danger'
        );
    }

    redirectWithMessage(
        'Unable to register the patient at this time. Please try again.',
        'danger'
    );
}
