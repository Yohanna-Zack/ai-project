<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('patients');
require_once __DIR__ . '/db_connect.php';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    }
    $fullName = trim($_POST['full_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $dob = $_POST['dob'] ?? '';
    $notes = trim($_POST['notes'] ?? '');

    $dobDate = $dob !== '' ? DateTime::createFromFormat('!Y-m-d', $dob) : null;
    if ($error === '' && ($fullName === '' || strlen($fullName) > 120 || strlen($phone) > 30
        || strlen($email) > 150 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))
        || ($dob !== '' && (!$dobDate || $dobDate->format('Y-m-d') !== $dob || $dob > date('Y-m-d'))))) {
        $error = 'Enter a valid name, contact detail, and date of birth.';
    }
    if ($error === '') {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO patients (full_name, phone, email, dob, notes) VALUES (:full_name, :phone, :email, :dob, :notes)');
            $stmt->execute([
                ':full_name' => $fullName,
                ':phone' => $phone !== '' ? $phone : null,
                ':email' => $email !== '' ? $email : null,
                ':dob' => $dob !== '' ? $dob : null,
                ':notes' => $notes !== '' ? $notes : null,
            ]);
            $patientId = (int) $pdo->lastInsertId();
            logActivity($pdo, (int) $_SESSION['user_id'], 'patient_created', 'patient', 'Created patient record', $patientId);
            $pdo->commit();
            header('Location: patients.php?status=created');
            exit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Patient creation failed: ' . $e->getMessage());
            $error = 'The patient could not be saved. Please review the details and try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Patient</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <div class="container py-5" style="max-width: 620px;">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h4 class="mb-0">Add New Patient</h4>
            </div>
            <div class="card-body">
                <?php if (!empty($error)): ?>
                    <div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <form method="POST" action="add_patient.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="mb-3">
                        <label class="form-label">Full Name</label>
                        <input type="text" name="full_name" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Phone</label>
                        <input type="text" name="phone" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Email</label>
                        <input type="email" name="email" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Date of Birth</label>
                        <input type="date" name="dob" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes</label>
                        <textarea name="notes" class="form-control" rows="3"></textarea>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-success">Save Patient</button>
                        <a href="patients.php" class="btn btn-outline-secondary">Back</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</body>
</html>
