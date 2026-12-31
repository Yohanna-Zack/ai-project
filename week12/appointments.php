<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('appointments');
require_once __DIR__ . '/db_connect.php';

$staffs = $pdo->query('SELECT id, full_name FROM users WHERE role = "staff" OR role = "admin" ORDER BY full_name ASC')->fetchAll();
$appointments = $pdo->query('SELECT a.id, p.full_name AS patient_name, u.full_name AS staff_name, a.appointment_date, a.status, a.notes FROM appointments a JOIN patients p ON p.id = a.patient_id JOIN users u ON u.id = a.staff_id ORDER BY a.appointment_date DESC')->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Appointments</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <div class="container py-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2>Follow-Up Appointments</h2>
            <div class="btn-group">
                <a href="add_appointment.php" class="btn btn-primary">Schedule Appointment</a>
                <a href="<?php echo ($_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'staff_dashboard.php'; ?>" class="btn btn-secondary">Dashboard</a>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-body p-0">
                <table class="table table-striped table-hover mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th>Patient</th>
                            <th>Staff</th>
                            <th>Date</th>
                            <th>Status</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($appointments)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">No appointments scheduled.</td></tr>
                        <?php else: ?>
                            <?php foreach ($appointments as $row): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['patient_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($row['staff_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($row['appointment_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><span class="badge bg-info text-dark"><?php echo htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                                    <td><?php echo htmlspecialchars($row['notes'] ?? 'No notes', ENT_QUOTES, 'UTF-8'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>
