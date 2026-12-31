<?php
declare(strict_types=1);

session_start();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = $_SESSION['flash_message'] ?? null;
$messageType = $_SESSION['flash_type'] ?? 'info';

unset($_SESSION['flash_message'], $_SESSION['flash_type']);

$allowedTypes = ['success', 'danger', 'warning', 'info'];

if (!in_array($messageType, $allowedTypes, true)) {
    $messageType = 'info';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Register Patient | School Clinic</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >
    <style>
        body {
            background: #f4f7fb;
        }

        .registration-card {
            max-width: 850px;
            margin: 40px auto;
            border: 0;
            border-radius: 16px;
            box-shadow: 0 5px 22px rgba(0, 0, 0, 0.07);
        }

        .card-header {
            background: #12345a;
            color: #fff;
            padding: 22px;
            border-radius: 16px 16px 0 0 !important;
        }
    </style>
</head>
<body>

<nav class="navbar navbar-dark" style="background:#12345a">
    <div class="container">
        <a class="navbar-brand fw-bold" href="dashboard.php">
            School Clinic Management System
        </a>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            Dashboard
        </a>
    </div>
</nav>

<main class="container px-3">
    <div class="card registration-card">

        <div class="card-header">
            <h3 class="mb-1">Patient Registration</h3>
            <p class="mb-0">Enter the patient's information below.</p>
        </div>

        <div class="card-body p-4 p-md-5">

            <?php if ($message !== null): ?>
                <div
                    class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible fade show"
                    role="alert"
                >
                    <?= htmlspecialchars((string)$message, ENT_QUOTES, 'UTF-8') ?>

                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="alert"
                        aria-label="Close"
                    ></button>
                </div>
            <?php endif; ?>

            <form action="process_patient.php" method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
                >

                <div class="row g-3">

                    <div class="col-md-6">
                        <label for="student_id" class="form-label">
                            Patient Number / Student ID
                        </label>
                        <input
                            type="text"
                            class="form-control"
                            id="student_id"
                            name="student_id"
                            maxlength="50"
                            required
                        >
                    </div>

                    <div class="col-md-6">
                        <label for="patient_type" class="form-label">
                            Patient Type
                        </label>
                        <select
                            class="form-select"
                            id="patient_type"
                            name="patient_type"
                            required
                        >
                            <option value="">Select patient type</option>
                            <option value="Student">Student</option>
                            <option value="Teacher">Teacher</option>
                            <option value="Staff">Staff</option>
                        </select>
                    </div>

                    <div class="col-md-6">
                        <label for="first_name" class="form-label">
                            First Name
                        </label>
                        <input
                            type="text"
                            class="form-control"
                            id="first_name"
                            name="first_name"
                            maxlength="100"
                            autocomplete="given-name"
                            required
                        >
                    </div>

                    <div class="col-md-6">
                        <label for="last_name" class="form-label">
                            Last Name
                        </label>
                        <input
                            type="text"
                            class="form-control"
                            id="last_name"
                            name="last_name"
                            maxlength="100"
                            autocomplete="family-name"
                            required
                        >
                    </div>

                    <div class="col-md-6">
                        <label for="date_of_birth" class="form-label">
                            Date of Birth
                        </label>
                        <input
                            type="date"
                            class="form-control"
                            id="date_of_birth"
                            name="date_of_birth"
                            max="<?= date('Y-m-d') ?>"
                            required
                        >
                    </div>

                    <div class="col-md-6">
                        <label for="email" class="form-label">
                            Email Address
                        </label>
                        <input
                            type="email"
                            class="form-control"
                            id="email"
                            name="email"
                            maxlength="254"
                            autocomplete="email"
                            required
                        >
                    </div>

                </div>

                <div class="d-flex flex-wrap gap-2 mt-4">
                    <button type="submit" class="btn btn-primary px-4">
                        Register Patient
                    </button>

                    <a href="dashboard.php" class="btn btn-outline-secondary">
                        Cancel
                    </a>
                </div>

            </form>
        </div>
    </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
