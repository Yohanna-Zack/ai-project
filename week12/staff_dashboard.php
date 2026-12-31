<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/db_connect.php';

$permissions = $_SESSION['permissions'] ?? [];
$canViewInventory = ($_SESSION['role'] ?? '') === 'admin' || in_array('inventory', $permissions, true);
$canViewPatients = ($_SESSION['role'] ?? '') === 'admin' || in_array('patients', $permissions, true);
$canViewAppointments = ($_SESSION['role'] ?? '') === 'admin' || in_array('appointments', $permissions, true);
$canViewSales = ($_SESSION['role'] ?? '') === 'admin' || in_array('sales', $permissions, true);
$canViewWallets = ($_SESSION['role'] ?? '') === 'admin' || in_array('wallets', $permissions, true);
$summary = $canViewInventory ? (int) $pdo->query('SELECT COUNT(*) FROM medications')->fetchColumn() : 0;
$patientCount = $canViewPatients ? (int) $pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn() : 0;
$appointments = $canViewAppointments ? $pdo->query('SELECT a.id, p.full_name, a.appointment_date, a.status FROM appointments a JOIN patients p ON p.id = a.patient_id WHERE a.status = "scheduled" AND a.appointment_date >= NOW() ORDER BY a.appointment_date ASC LIMIT 5')->fetchAll() : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <nav class="navbar navbar-primary bg-primary px-4">
        <span class="navbar-brand mb-0 h1 text-white">Pharmacy Staff Operations</span>
        <div class="d-flex align-items-center gap-3 text-white">
            <span><?php echo htmlspecialchars($_SESSION['full_name'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars($_SESSION['role'], ENT_QUOTES, 'UTF-8'); ?>)</span>
            <a href="logout.php" class="btn btn-sm btn-light">Logout</a>
        </div>
    </nav>

    <div class="container py-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2>Daily Operations</h2>
            <div class="btn-group">
                <?php if ($canViewPatients): ?><a href="patients.php" class="btn btn-outline-primary">Patients</a><?php endif; ?>
                <?php if ($canViewAppointments): ?><a href="appointments.php" class="btn btn-outline-secondary">Appointments</a><?php endif; ?>
                <?php if ($canViewSales): ?><a href="sales.php" class="btn btn-success">Sales</a><?php endif; ?>
                <?php if ($canViewWallets): ?><a href="wallets.php" class="btn btn-outline-info">Wallets</a><?php endif; ?>
            </div>
        </div>

        <div class="row g-4 mb-4">
            <?php if ($canViewInventory): ?><div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted">Available Medicines</div><h3><?php echo $summary; ?></h3></div></div></div><?php endif; ?>
            <?php if ($canViewPatients): ?><div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted">Registered Patients</div><h3><?php echo $patientCount; ?></h3></div></div></div><?php endif; ?>
            <?php if ($canViewAppointments): ?><div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted">Appointments</div><h3><?php echo count($appointments); ?></h3></div></div></div><?php endif; ?>
        </div>

        <?php if ($canViewAppointments): ?><div class="card">
            <div class="card-header bg-secondary text-white"><strong>Upcoming Patient Visits</strong></div>
            <div class="card-body">
                <?php if (empty($appointments)): ?>
                    <div class="text-muted">No upcoming appointments scheduled.</div>
                <?php else: ?>
                    <table class="table table-striped mb-0">
                        <thead><tr><th>Patient</th><th>Date</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($appointments as $item): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($item['full_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($item['appointment_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><span class="badge bg-info text-dark"><?php echo htmlspecialchars($item['status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div><?php endif; ?>
        </div>
    </div>
</body>
</html>
