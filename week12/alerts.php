<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('inventory');
require_once __DIR__ . '/db_connect.php';

$expiringItems = $pdo->query('SELECT m.name, s.batch_number, s.expiry_date, s.quantity, m.min_stock_level FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" WHERE s.quantity > 0 AND s.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY) AND s.expiry_date >= CURDATE() ORDER BY s.expiry_date ASC')->fetchAll();
$expiredItems = $pdo->query('SELECT m.name, s.batch_number, s.expiry_date, s.quantity FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" WHERE s.quantity > 0 AND s.expiry_date < CURDATE() ORDER BY s.expiry_date ASC')->fetchAll();
$lowStockItems = $pdo->query('SELECT m.name, s.batch_number, s.quantity, m.min_stock_level FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" JOIN (SELECT s2.medication_id, SUM(s2.quantity) AS quantity FROM stocks s2 JOIN stock_locations l2 ON l2.id = s2.location_id AND l2.status = "active" WHERE s2.expiry_date >= CURDATE() GROUP BY s2.medication_id) available_stock ON available_stock.medication_id = m.id WHERE s.quantity > 0 AND s.expiry_date >= CURDATE() AND available_stock.quantity <= m.min_stock_level ORDER BY s.quantity ASC')->fetchAll();
$reorderReport = $pdo->query('SELECT m.name, COALESCE(available_stock.quantity, 0) AS current_stock, m.min_stock_level, GREATEST(m.min_stock_level - COALESCE(available_stock.quantity, 0), 0) AS recommended_reorder FROM medications m LEFT JOIN (SELECT s.medication_id, SUM(s.quantity) AS quantity FROM stocks s JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" WHERE s.expiry_date >= CURDATE() GROUP BY s.medication_id) available_stock ON available_stock.medication_id = m.id WHERE COALESCE(available_stock.quantity, 0) <= m.min_stock_level ORDER BY current_stock ASC')->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory Alerts</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <div class="container py-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2>Inventory Alert Center</h2>
            <a href="<?php echo ($_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'staff_dashboard.php'; ?>" class="btn btn-secondary">Back to Dashboard</a>
        </div>

        <div class="row g-4">
            <div class="col-md-4">
                <div class="card border-warning h-100">
                    <div class="card-header bg-warning text-dark"><strong>Expiring Within 30 Days</strong></div>
                    <div class="card-body">
                        <?php if (empty($expiringItems)): ?>
                            <div class="text-muted">No products expiring soon.</div>
                        <?php else: ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($expiringItems as $item): ?>
                                    <li class="list-group-item">
                                        <strong><?php echo htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                        <small>Batch: <?php echo htmlspecialchars($item['batch_number'], ENT_QUOTES, 'UTF-8'); ?> | Expiry: <?php echo htmlspecialchars($item['expiry_date'], ENT_QUOTES, 'UTF-8'); ?> | Qty: <?php echo (int) $item['quantity']; ?></small>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card border-danger h-100">
                    <div class="card-header bg-danger text-white"><strong>Expired Products</strong></div>
                    <div class="card-body">
                        <?php if (empty($expiredItems)): ?>
                            <div class="text-muted">No expired batches.</div>
                        <?php else: ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($expiredItems as $item): ?>
                                    <li class="list-group-item d-flex justify-content-between align-items-center">
                                        <span><?php echo htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8'); ?><br><small class="text-muted">Batch: <?php echo htmlspecialchars($item['batch_number'], ENT_QUOTES, 'UTF-8'); ?> | Expired: <?php echo htmlspecialchars($item['expiry_date'], ENT_QUOTES, 'UTF-8'); ?></small></span>
                                        <span class="badge bg-danger rounded-pill"><?php echo (int) $item['quantity']; ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card border-danger h-100">
                    <div class="card-header bg-danger text-white"><strong>Low Stock & Reorder</strong></div>
                    <div class="card-body">
                        <?php if (empty($lowStockItems)): ?>
                            <div class="text-muted">Stock levels are healthy.</div>
                        <?php else: ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($lowStockItems as $item): ?>
                                    <li class="list-group-item d-flex justify-content-between align-items-center">
                                        <span><?php echo htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8'); ?><br><small class="text-muted">Batch: <?php echo htmlspecialchars($item['batch_number'], ENT_QUOTES, 'UTF-8'); ?> | Reorder: <?php echo (int) $item['min_stock_level']; ?></small></span>
                                        <span class="badge bg-danger rounded-pill"><?php echo (int) $item['quantity']; ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow-sm mt-4">
            <div class="card-header bg-secondary text-white"><strong>Reorder Report</strong></div>
            <div class="card-body p-0">
                <table class="table table-striped table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th>Current Stock</th>
                            <th>Reorder Level</th>
                            <th>Recommended Reorder</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($reorderReport)): ?>
                            <tr><td colspan="4" class="text-center text-muted py-4">No reorder actions required.</td></tr>
                        <?php else: ?>
                            <?php foreach ($reorderReport as $item): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo (int) $item['current_stock']; ?></td>
                                    <td><?php echo (int) $item['min_stock_level']; ?></td>
                                    <td><?php echo (int) $item['recommended_reorder']; ?></td>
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
