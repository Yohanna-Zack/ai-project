<?php
declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/auth_clinic.php';

requireRole(['doctor']);

$doctorId = (int) $_SESSION['staff_id'];

$statsQuery = $pdo->prepare("
    SELECT
        COUNT(*) AS total_visits,
        SUM(status = 'waiting') AS waiting,
        SUM(status = 'in_consultation') AS in_consultation,
        SUM(status = 'completed') AS completed
    FROM clinic_visits
    WHERE doctor_id = ?
      AND visit_date >= CURDATE()
      AND visit_date < CURDATE() + INTERVAL 1 DAY
");
$statsQuery->execute([$doctorId]);
$stats = $statsQuery->fetch();

$visitsQuery = $pdo->prepare("
    SELECT
        v.id,
        v.visit_date,
        v.symptoms,
        v.status,
        p.student_id,
        p.full_name,
        p.class_name
    FROM clinic_visits v
    INNER JOIN patients p ON p.id = v.patient_id
    WHERE v.doctor_id = ?
    ORDER BY
        CASE WHEN v.status = 'waiting' THEN 0 ELSE 1 END,
        v.visit_date DESC
    LIMIT 10
");
$visitsQuery->execute([$doctorId]);
$visits = $visitsQuery->fetchAll();

$doctorName = $_SESSION['full_name'] ?? 'Doctor';

function statusClass(string $status): string
{
    return match ($status) {
        'waiting'          => 'warning',
        'in_consultation'  => 'primary',
        'completed'        => 'success',
        'referred'         => 'danger',
        default            => 'secondary',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Doctor Dashboard | School Clinic</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">
    <style>
        body { background: #f4f7fb; color: #253247; }
        .sidebar { background: #102a43; min-height: 100vh; }
        .sidebar a {
            color: #d9e5f2; display: block; padding: 12px 16px;
            text-decoration: none; border-radius: 8px; margin-bottom: 5px;
        }
        .sidebar a:hover, .sidebar a.active { background: #1d4669; color: white; }
        .stat-card { border: 0; border-radius: 14px; }
        .stat-number { font-size: 1.8rem; font-weight: 700; }
        .main-content { padding: 28px; }
        .table th { color: #536579; font-weight: 600; }
    </style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <aside class="col-md-2 sidebar p-3">
            <h5 class="text-white mb-4">School Clinic</h5>
            <a class="active" href="doctor_dashboard.php">Doctor Dashboard</a>
            <a href="patients.php">Patients</a>
            <a href="consultations.php">Consultations</a>
            <a href="medical_records.php">Medical Records</a>
            <a href="logout.php">Sign Out</a>
        </aside>

        <main class="col-md-10 main-content">
            <div class="d-flex justify-content-between align-items-center
                        flex-wrap gap-2 mb-4">
                <div>
                    <h3 class="mb-1">Doctor Dashboard</h3>
                    <p class="text-secondary mb-0">
                        Welcome, Dr. <?= escapeHtml($doctorName) ?>
                    </p>
                </div>
                <span class="badge text-bg-light p-3">
                    <?= date('l, d M Y') ?>
                </span>
            </div>

            <div class="row g-3 mb-4">
                <?php
                $cards = [
                    ['Today’s Visits', (int)($stats['total_visits'] ?? 0),
                        'primary'],
                    ['Waiting', (int)($stats['waiting'] ?? 0), 'warning'],
                    ['In Consultation',
                        (int)($stats['in_consultation'] ?? 0), 'info'],
                    ['Completed', (int)($stats['completed'] ?? 0), 'success'],
                ];
                foreach ($cards as [$label, $number, $color]):
                ?>
                <div class="col-12 col-sm-6 col-xl-3">
                    <div class="card stat-card shadow-sm h-100">
                        <div class="card-body">
                            <p class="text-secondary mb-2">
                                <?= escapeHtml($label) ?>
                            </p>
                            <div class="stat-number text-<?= $color ?>">
                                <?= $number ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="mb-3">Recent Assigned Visits</h5>
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                            <tr>
                                <th>Student ID</th>
                                <th>Student</th>
                                <th>Class</th>
                                <th>Visit Time</th>
                                <th>Symptoms</th>
                                <th>Status</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (!$visits): ?>
                                <tr>
                                    <td colspan="6" class="text-center py-4">
                                        No visits have been assigned to you.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($visits as $visit): ?>
                                <tr>
                                    <td><?= escapeHtml($visit['student_id']) ?></td>
                                    <td><?= escapeHtml($visit['full_name']) ?></td>
                                    <td><?= escapeHtml($visit['class_name']) ?></td>
                                    <td>
                                        <?= escapeHtml(date(
                                            'd M Y, h:i A',
                                            strtotime($visit['visit_date'])
                                        )) ?>
                                    </td>
                                    <td>
                                        <?= escapeHtml($visit['symptoms'] ?: '—') ?>
                                    </td>
                                    <td>
                                        <span class="badge text-bg-<?= statusClass($visit['status']) ?>">
                                            <?= escapeHtml(ucwords(
                                                str_replace('_', ' ', $visit['status'])
                                            )) ?>
                                        </span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="small text-secondary mb-0">
                        Open an individual visit from the consultation module
                        to review the patient and record clinical findings.
                    </p>
                </div>
            </div>
        </main>
    </div>
</div>
</body>
</html>