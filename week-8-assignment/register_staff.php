<?php
declare(strict_types=1);

// require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireRole(['admin']);

$errors = [];
$success = '';

$fullName = '';
$email = '';
$phone = '';
$role = 'nurse';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();

    $fullName = trim((string)($_POST['full_name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $role = (string)($_POST['role'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    // Validate name.
    if ($fullName === '' || mb_strlen($fullName) > 150) {
        $errors[] = 'Enter a valid staff name (maximum 150 characters).';
    }

    // Validate email.
    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 150
    ) {
        $errors[] = 'Enter a valid email address.';
    }

    // Validate phone.
    if (strlen($phone) > 30) {
        $errors[] = 'Phone number must not exceed 30 characters.';
    }

    // Only permit staff roles that can be assigned here.
    if (!in_array($role, ['doctor', 'nurse'], true)) {
        $errors[] = 'Select a valid staff role.';
    }

    // Password strength.
    if (
        strlen($password) < 12 ||
        !preg_match('/[A-Z]/', $password) ||
        !preg_match('/[a-z]/', $password) ||
        !preg_match('/[0-9]/', $password) ||
        !preg_match('/[^a-zA-Z0-9]/', $password)
    ) {
        $errors[] = 'Password must contain at least 12 characters, '
                  . 'including uppercase and lowercase letters, '
                  . 'a number, and a special character.';
    }

    if ($password !== $confirmPassword) {
        $errors[] = 'Passwords do not match.';
    }

    if (!$errors) {
        try {
            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            $stmt = $pdo->prepare("
                INSERT INTO staff
                    (full_name, email, phone, password, role, status)
                VALUES
                    (:full_name, :email, :phone, :password, :role, 'active')
            ");

            $stmt->execute([
                ':full_name' => $fullName,
                ':email'     => $email,
                ':phone'     => $phone !== '' ? $phone : null,
                ':password'  => $passwordHash,
                ':role'      => $role,
            ]);

            $success = 'Staff account created successfully.';

            // Clear sensitive and previously submitted fields.
            $fullName = '';
            $email = '';
            $phone = '';
            $role = 'nurse';

            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $errors[] = 'This email address is already registered.';
            } else {
                error_log($e->getMessage());
                $errors[] = 'Unable to create the account. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Register Staff | School Clinic</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        body {
            background: #f4f7fb;
            color: #253247;
        }

        .sidebar {
            background: #102a43;
            min-height: 100vh;
        }

        .sidebar a {
            color: #d9e5f2;
            display: block;
            padding: 12px 16px;
            text-decoration: none;
            border-radius: 8px;
            margin-bottom: 5px;
        }

        .sidebar a:hover,
        .sidebar a.active {
            background: #1d4669;
            color: white;
        }

        .main-content {
            padding: 30px;
        }

        .form-card {
            max-width: 850px;
            border: 0;
            border-radius: 16px;
        }

        .form-label {
            font-weight: 600;
        }
    </style>
</head>

<body>
<div class="container-fluid">
    <div class="row">

        <aside class="col-md-2 sidebar p-3">
            <h5 class="text-white mb-4">School Clinic</h5>

            <a href="admin_dashboard.php">Admin Dashboard</a>
            <a class="active" href="register_staff.php">Register Staff</a>
            <a href="staff_list.php">Manage Staff</a>
            <a href="logout.php">Sign Out</a>
        </aside>

        <main class="col-md-10 main-content">

            <div class="mb-4">
                <h3>Register Staff</h3>
                <p class="text-secondary">
                    Create an account for a doctor or nurse.
                </p>
            </div>

            <div class="card form-card shadow-sm">
                <div class="card-body p-4 p-md-5">

                    <?php if ($success !== ''): ?>
                        <div class="alert alert-success" role="status">
                            <?= escapeHtml($success) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($errors): ?>
                        <div class="alert alert-danger" role="alert">
                            <strong>Please correct the following:</strong>
                            <ul class="mb-0 mt-2">
                                <?php foreach ($errors as $error): ?>
                                    <li><?= escapeHtml($error) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="register_staff.php">
                        <input type="hidden"
                               name="csrf_token"
                               value="<?= escapeHtml(csrfToken()) ?>">

                        <div class="row g-3">

                            <div class="col-md-6">
                                <label for="full_name" class="form-label">
                                    Full Name *
                                </label>
                                <input type="text"
                                       class="form-control"
                                       id="full_name"
                                       name="full_name"
                                       maxlength="150"
                                       autocomplete="name"
                                       value="<?= escapeHtml($fullName) ?>"
                                       required>
                            </div>

                            <div class="col-md-6">
                                <label for="email" class="form-label">
                                    Email Address *
                                </label>
                                <input type="email"
                                       class="form-control"
                                       id="email"
                                       name="email"
                                       maxlength="150"
                                       autocomplete="email"
                                       value="<?= escapeHtml($email) ?>"
                                       required>
                            </div>

                            <div class="col-md-6">
                                <label for="phone" class="form-label">
                                    Phone Number
                                </label>
                                <input type="tel"
                                       class="form-control"
                                       id="phone"
                                       name="phone"
                                       maxlength="30"
                                       autocomplete="tel"
                                       value="<?= escapeHtml($phone) ?>">
                            </div>

                            <div class="col-md-6">
                                <label for="role" class="form-label">
                                    Staff Role *
                                </label>
                                <select class="form-select"
                                        id="role"
                                        name="role"
                                        required>
                                    <option value="nurse"
                                        <?= $role === 'nurse' ? 'selected' : '' ?>>
                                        Nurse
                                    </option>
                                    <option value="doctor"
                                        <?= $role === 'doctor' ? 'selected' : '' ?>>
                                        Doctor
                                    </option>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label for="password" class="form-label">
                                    Temporary Password *
                                </label>
                                <input type="password"
                                       class="form-control"
                                       id="password"
                                       name="password"
                                       minlength="12"
                                       autocomplete="new-password"
                                       required>
                                <div class="form-text">
                                    At least 12 characters, with uppercase,
                                    lowercase, a number, and a special character.
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label for="confirm_password"
                                       class="form-label">
                                    Confirm Password *
                                </label>
                                <input type="password"
                                       class="form-control"
                                       id="confirm_password"
                                       name="confirm_password"
                                       minlength="12"
                                       autocomplete="new-password"
                                       required>
                            </div>

                            <div class="col-12 mt-4">
                                <button type="submit"
                                        class="btn btn-primary px-4">
                                    Create Staff Account
                                </button>

                                <a href="admin_dashboard.php"
                                   class="btn btn-outline-secondary ms-2">
                                    Cancel
                                </a>
                            </div>

                        </div>
                    </form>
                </div>
            </div>

        </main>
    </div>
</div>
</body>
</html>