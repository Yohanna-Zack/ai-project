<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('appointments');
require_once __DIR__ . '/db_connect.php';

$error = '';

$patients = $pdo->query('SELECT id, full_name FROM patients ORDER BY full_name ASC')->fetchAll();
$staffUsers = $pdo->query("SELECT id, full_name FROM users WHERE status = 'active' ORDER BY full_name ASC")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    }
    $patientId = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
    $staffId = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT);
    $appointmentDateInput = trim((string) ($_POST['appointment_date'] ?? ''));
    $appointmentDate = str_replace('T', ' ', $appointmentDateInput);
    if (strlen($appointmentDate) === 16) {
        $appointmentDate .= ':00';
    }
    $status = (string) ($_POST['status'] ?? 'scheduled');
    $notes = trim($_POST['notes'] ?? '');
    $parsedAppointment = DateTime::createFromFormat('!Y-m-d H:i:s', $appointmentDate);

    if ($error === '' && ($patientId === false || $patientId <= 0 || $staffId === false || $staffId <= 0 || !$parsedAppointment
        || $parsedAppointment->format('Y-m-d H:i:s') !== $appointmentDate
        || !in_array($status, ['scheduled', 'completed', 'cancelled'], true))) {
        $error = 'Please select patient, staff, and appointment date.';
    }
    if ($error === '') {
        $staffStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id = :id AND status = "active"');
        $staffStmt->execute([':id' => $staffId]);
        if ((int) $staffStmt->fetchColumn() !== 1) {
            $error = 'Please select patient, staff, and appointment date.';
        }
    }
    if ($error === '') {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO appointments (patient_id, staff_id, appointment_date, status, notes) VALUES (:patient_id, :staff_id, :appointment_date, :status, :notes)');
            $stmt->execute([
                ':patient_id' => $patientId,
                ':staff_id' => $staffId,
                ':appointment_date' => $appointmentDate,
                ':status' => $status,
                ':notes' => $notes !== '' ? $notes : null,
            ]);
            $appointmentId = (int) $pdo->lastInsertId();
            logActivity($pdo, (int) $_SESSION['user_id'], 'appointment_created', 'appointment', 'Scheduled appointment', $appointmentId);
            $pdo->commit();
            header('Location: appointments.php?status=created');
            exit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Appointment creation failed: ' . $e->getMessage());
            $error = 'The appointment could not be saved. Please check the selected patient and staff member.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Schedule Appointment</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <div class="container py-5" style="max-width: 620px;">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h4 class="mb-0">Schedule Follow-Up</h4>
            </div>
            <div class="card-body">
                <?php if (!empty($error)): ?>
                    <div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <form method="POST" action="add_appointment.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="mb-3">
                        <label class="form-label">Patient</label>
                        <select name="patient_id" class="form-select" required>
                            <option value="">Select patient</option>
                            <?php foreach ($patients as $patient): ?>
                                <option value="<?php echo (int) $patient['id']; ?>"><?php echo htmlspecialchars($patient['full_name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Assigned Staff</label>
                        <select name="staff_id" class="form-select" required>
                            <option value="">Select staff</option>
                            <?php foreach ($staffUsers as $staff): ?>
                                <option value="<?php echo (int) $staff['id']; ?>"><?php echo htmlspecialchars($staff['full_name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Appointment Date</label>
                        <input type="datetime-local" name="appointment_date" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Status</label>
                        <select name="status" class="form-select">
                            <option value="scheduled">Scheduled</option>
                            <option value="completed">Completed</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes</label>
                        <textarea name="notes" class="form-control" rows="3"></textarea>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-success">Schedule</button>
                        <a href="appointments.php" class="btn btn-outline-secondary">Back</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</body>
</html>
