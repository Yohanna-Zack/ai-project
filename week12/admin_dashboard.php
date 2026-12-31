<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/profit_calculator.php';

function validDashboardDate(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

$startDate = (string) ($_GET['start_date'] ?? date('Y-m-01'));
$endDate = (string) ($_GET['end_date'] ?? date('Y-m-d'));
if (!validDashboardDate($startDate) || !validDashboardDate($endDate) || $startDate > $endDate
    || (strtotime($endDate) - strtotime($startDate)) > 366 * 86400) {
    http_response_code(400);
    exit('Select a valid date range of up to one year.');
}

$totalMedications = (int) $pdo->query('SELECT COUNT(*) FROM medications')->fetchColumn();
$inventoryStats = $pdo->query('SELECT COUNT(*) AS products, SUM(CASE WHEN COALESCE(stock_total.quantity, 0) <= m.min_stock_level THEN 1 ELSE 0 END) AS low_stock, SUM(CASE WHEN COALESCE(stock_total.quantity, 0) = 0 THEN 1 ELSE 0 END) AS out_of_stock FROM medications m LEFT JOIN (SELECT s.medication_id, SUM(s.quantity) AS quantity FROM stocks s JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" WHERE s.expiry_date >= CURDATE() GROUP BY s.medication_id) stock_total ON stock_total.medication_id = m.id')->fetch();
$totalLowStock = (int) $inventoryStats['low_stock'];
$totalOutOfStock = (int) $inventoryStats['out_of_stock'];
$totalPatients = (int) $pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
$totalSales = (float) $pdo->query('SELECT COALESCE(SUM(total_amount), 0) FROM sales')->fetchColumn();
$periodSalesStmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0) AS revenue, COUNT(*) AS transactions FROM sales WHERE sale_date BETWEEN :start_date AND :end_date');
$periodSalesStmt->execute([':start_date' => $startDate . ' 00:00:00', ':end_date' => $endDate . ' 23:59:59']);
$periodSales = $periodSalesStmt->fetch();
$todaySales = (float) $pdo->query("SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE sale_date >= CURDATE() AND sale_date < DATE_ADD(CURDATE(), INTERVAL 1 DAY)")->fetchColumn();
$weeklyStart = 'DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)';
$weeklySales = (float) $pdo->query('SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE sale_date >= ' . $weeklyStart . ' AND sale_date < DATE_ADD(' . $weeklyStart . ', INTERVAL 7 DAY)')->fetchColumn();
$monthlyStart = "DATE_FORMAT(CURDATE(), '%Y-%m-01')";
$monthlySales = (float) $pdo->query('SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE sale_date >= ' . $monthlyStart . ' AND sale_date < DATE_ADD(' . $monthlyStart . ', INTERVAL 1 MONTH)')->fetchColumn();
$yearlySales = (float) $pdo->query('SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE sale_date >= MAKEDATE(YEAR(CURDATE()), 1) AND sale_date < MAKEDATE(YEAR(CURDATE()) + 1, 1)')->fetchColumn();
$transactionCount = (int) $periodSales['transactions'];
$inventoryValue = (float) $pdo->query('SELECT COALESCE(SUM(s.quantity * m.price), 0) FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" WHERE s.expiry_date >= CURDATE()')->fetchColumn();
$inventoryCost = (float) $pdo->query('SELECT COALESCE(SUM(s.quantity * s.unit_cost), 0) FROM stocks s JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" WHERE s.expiry_date >= CURDATE()')->fetchColumn();
$selectedRangeEnd = (new DateTimeImmutable($endDate))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
$selectedRangeProfit = calculateProfitForPeriod($pdo, $startDate . ' 00:00:00', $selectedRangeEnd);
$periodExpenses = $selectedRangeProfit['expenses'];
$periodPurchaseStmt = $pdo->prepare('SELECT COALESCE(SUM(total_cost), 0) FROM purchases WHERE created_at BETWEEN :start_date AND :end_date');
$periodPurchaseStmt->execute([':start_date' => $startDate . ' 00:00:00', ':end_date' => $endDate . ' 23:59:59']);
$periodPurchases = (float) $periodPurchaseStmt->fetchColumn();
$today = new DateTimeImmutable((string) $pdo->query('SELECT CURDATE()')->fetchColumn());
$tomorrow = $today->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
$todayStart = $today->format('Y-m-d') . ' 00:00:00';
$dailyProfit = calculateProfitForPeriod($pdo, $todayStart, $tomorrow);
$monthlyProfit = calculateProfitForPeriod($pdo, $today->format('Y-m-01') . ' 00:00:00', $tomorrow);
$yearlyProfit = calculateProfitForPeriod($pdo, $today->format('Y-01-01') . ' 00:00:00', $tomorrow);
$lowStockItems = $pdo->query('SELECT m.name, COALESCE(SUM(CASE WHEN l.id IS NOT NULL THEN s.quantity ELSE 0 END), 0) AS quantity, m.min_stock_level FROM medications m LEFT JOIN stocks s ON s.medication_id = m.id AND s.expiry_date >= CURDATE() LEFT JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" GROUP BY m.id, m.name, m.min_stock_level HAVING COALESCE(SUM(CASE WHEN l.id IS NOT NULL THEN s.quantity ELSE 0 END), 0) <= m.min_stock_level ORDER BY quantity ASC LIMIT 5')->fetchAll();
$expiringItems = $pdo->query('SELECT m.name, s.batch_number, s.expiry_date, s.quantity FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" WHERE s.quantity > 0 AND s.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY) AND s.expiry_date >= CURDATE() ORDER BY s.expiry_date ASC LIMIT 5')->fetchAll();
$recentSales = $pdo->query('SELECT s.id, s.invoice_number, s.total_amount, s.sale_date, p.full_name AS customer_name FROM sales s LEFT JOIN patients p ON p.id = s.customer_id ORDER BY s.sale_date DESC LIMIT 5')->fetchAll();
$topProductsStmt = $pdo->prepare('SELECT m.name, SUM(si.quantity) AS sold_qty, SUM(si.subtotal - si.discount_amount + si.tax_amount) AS revenue FROM sale_items si JOIN medications m ON m.id = si.medication_id JOIN sales s ON s.id = si.sale_id WHERE s.sale_date BETWEEN :start_date AND :end_date GROUP BY m.id ORDER BY sold_qty DESC LIMIT 5');
$topProductsStmt->execute([':start_date' => $startDate . ' 00:00:00', ':end_date' => $endDate . ' 23:59:59']);
$topProducts = $topProductsStmt->fetchAll();
$paymentStmt = $pdo->prepare('SELECT pr.payment_method, SUM(pr.amount) AS total FROM payment_records pr JOIN sales s ON s.id = pr.sale_id WHERE s.sale_date BETWEEN :start_date AND :end_date GROUP BY pr.payment_method ORDER BY total DESC');
$paymentStmt->execute([':start_date' => $startDate . ' 00:00:00', ':end_date' => $endDate . ' 23:59:59']);
$paymentBreakdown = $paymentStmt->fetchAll();
$dailySalesStmt = $pdo->prepare('SELECT DATE(sale_date) AS sale_day, SUM(total_amount) AS revenue FROM sales WHERE sale_date BETWEEN :start_date AND :end_date GROUP BY DATE(sale_date) ORDER BY sale_day');
$dailySalesStmt->execute([':start_date' => $startDate . ' 00:00:00', ':end_date' => $endDate . ' 23:59:59']);
$dailySales = $dailySalesStmt->fetchAll();
$recentActivities = $pdo->query('SELECT a.action, a.entity, a.created_at, u.full_name FROM staff_activity_log a JOIN users u ON u.id = a.user_id ORDER BY a.created_at DESC LIMIT 6')->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <nav class="navbar navbar-dark bg-dark px-4">
        <span class="navbar-brand mb-0 h1">Pharmacy Admin</span>
        <div class="d-flex align-items-center gap-3 text-white">
            <span>Welcome, <?php echo htmlspecialchars($_SESSION['full_name'], ENT_QUOTES, 'UTF-8'); ?></span>
            <a href="logout.php" class="btn btn-sm btn-outline-light">Logout</a>
        </div>
    </nav>

    <div class="container py-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2>Admin Operations</h2>
            <div class="d-flex flex-wrap gap-2">
                <a href="admin_users.php" class="btn btn-primary">Staff Management</a>
                <a href="medications.php" class="btn btn-outline-primary">Inventory</a>
                <a href="locations.php" class="btn btn-outline-warning">Locations / Transfers</a>
                <a href="supplier_receiving.php" class="btn btn-outline-success">Receive Stock</a>
                <a href="returns.php" class="btn btn-outline-danger">Returns</a>
                <a href="expenses.php" class="btn btn-outline-dark">Expenses</a>
                <a href="alerts.php" class="btn btn-warning">Alerts</a>
                <a href="sales.php" class="btn btn-success">Sales</a>
                <a href="wallets.php" class="btn btn-info text-white">Wallets</a>
                <a href="reports.php" class="btn btn-secondary">Reports</a>
            </div>
        </div>

        <form method="get" class="card card-body mb-4">
            <div class="row g-3 align-items-end">
                <div class="col-md-4"><label class="form-label" for="start_date">Sales from</label><input class="form-control" type="date" id="start_date" name="start_date" value="<?php echo htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8'); ?>" required></div>
                <div class="col-md-4"><label class="form-label" for="end_date">Sales to</label><input class="form-control" type="date" id="end_date" name="end_date" value="<?php echo htmlspecialchars($endDate, ENT_QUOTES, 'UTF-8'); ?>" required></div>
                <div class="col-md-4"><button class="btn btn-primary w-100" type="submit">Update date range</button></div>
            </div>
        </form>

        <div class="row g-4 mb-4">
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-primary h-100"><div class="card-body"><div class="text-muted">Medications</div><h3><?php echo $totalMedications; ?></h3></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-warning h-100"><div class="card-body"><div class="text-muted">Low Stock</div><h3><?php echo $totalLowStock; ?></h3></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-info h-100"><div class="card-body"><div class="text-muted">Patients</div><h3><?php echo $totalPatients; ?></h3></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-success h-100"><div class="card-body"><div class="text-muted">All-time Sales</div><h3><?php echo formatCurrency((float) $totalSales); ?></h3></div></div></div>
        </div>
        <div class="row g-4 mb-4">
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-success h-100"><div class="card-body"><div class="text-muted">Estimated profit (selected range)</div><h4><?php echo $selectedRangeProfit['profit'] === null ? 'Missing cost data' : formatCurrency($selectedRangeProfit['profit']); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-danger h-100"><div class="card-body"><div class="text-muted">Operating expenses</div><h4><?php echo formatCurrency($periodExpenses); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-warning h-100"><div class="card-body"><div class="text-muted">Supplier receipts</div><h4><?php echo formatCurrency($periodPurchases); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-info h-100"><div class="card-body"><div class="text-muted">Inventory cost valuation</div><h4><?php echo formatCurrency($inventoryCost); ?></h4></div></div></div>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-12 col-sm-6 col-xl-4"><div class="card border-success h-100"><div class="card-body"><div class="text-muted">Today's profit</div><h4><?php echo $dailyProfit['profit'] === null ? 'Missing cost data' : formatCurrency($dailyProfit['profit']); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-4"><div class="card border-success h-100"><div class="card-body"><div class="text-muted">This month's profit</div><h4><?php echo $monthlyProfit['profit'] === null ? 'Missing cost data' : formatCurrency($monthlyProfit['profit']); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-4"><div class="card border-success h-100"><div class="card-body"><div class="text-muted">This year's profit</div><h4><?php echo $yearlyProfit['profit'] === null ? 'Missing cost data' : formatCurrency($yearlyProfit['profit']); ?></h4></div></div></div>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-dark h-100"><div class="card-body"><div class="text-muted">Today</div><h4><?php echo formatCurrency((float) $todaySales); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-dark h-100"><div class="card-body"><div class="text-muted">This month</div><h4><?php echo formatCurrency((float) $monthlySales); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-dark h-100"><div class="card-body"><div class="text-muted">Transactions (selected range)</div><h4><?php echo $transactionCount; ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-dark h-100"><div class="card-body"><div class="text-muted">Inventory value</div><h4><?php echo formatCurrency((float) $inventoryValue); ?></h4></div></div></div>
        </div>
        <div class="row g-4 mb-4">
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-primary h-100"><div class="card-body"><div class="text-muted">Selected range sales</div><h4><?php echo formatCurrency((float) $periodSales['revenue']); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-dark h-100"><div class="card-body"><div class="text-muted">This week</div><h4><?php echo formatCurrency($weeklySales); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-dark h-100"><div class="card-body"><div class="text-muted">This year</div><h4><?php echo formatCurrency($yearlySales); ?></h4></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="card border-danger h-100"><div class="card-body"><div class="text-muted">Out of stock</div><h4><?php echo $totalOutOfStock; ?></h4></div></div></div>
        </div>
        <div class="card mb-4">
            <div class="card-header bg-white"><strong>Sales by day</strong> <span class="text-muted small">(<?php echo htmlspecialchars($startDate . ' to ' . $endDate, ENT_QUOTES, 'UTF-8'); ?>)</span></div>
            <div class="card-body"><canvas id="sales-chart" height="90" aria-label="Sales by day chart"></canvas></div>
        </div>

        <div class="row g-4">
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header bg-warning text-dark"><strong>Low Stock Alerts</strong></div>
                    <div class="card-body">
                        <?php if (empty($lowStockItems)): ?>
                            <div class="text-muted">All stock levels are healthy.</div>
                        <?php else: ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($lowStockItems as $stock): ?>
                                    <li class="list-group-item d-flex justify-content-between align-items-center">
                                        <span><?php echo htmlspecialchars($stock['name'], ENT_QUOTES, 'UTF-8'); ?><br><small class="text-muted">Minimum level: <?php echo (int) $stock['min_stock_level']; ?></small></span>
                                        <span class="badge bg-danger rounded-pill"><?php echo (int) $stock['quantity']; ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header bg-info text-white"><strong>Near Expiry / Expired</strong></div>
                    <div class="card-body">
                        <?php if (empty($expiringItems)): ?>
                            <div class="text-muted">No expiry issues in the next 30 days.</div>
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
        </div>

        <div class="row g-4 mt-1">
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header bg-dark text-white"><strong>Best Selling Products</strong></div>
                    <div class="card-body">
                        <?php if (empty($topProducts)): ?>
                            <div class="text-muted">No product sales yet.</div>
                        <?php else: ?>
                            <table class="table table-sm mb-0">
                                <thead><tr><th>Item</th><th>Qty</th><th>Revenue</th></tr></thead>
                                <tbody>
                                    <?php foreach ($topProducts as $product): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo (int) $product['sold_qty']; ?></td>
                                            <td><?php echo formatCurrency((float) $product['revenue']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header bg-success text-white"><strong>Payment Breakdown</strong></div>
                    <div class="card-body">
                        <?php if (empty($paymentBreakdown)): ?>
                            <div class="text-muted">No payment records yet.</div>
                        <?php else: ?>
                            <canvas id="payment-chart" height="160" class="mb-3" aria-label="Payment methods breakdown"></canvas>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($paymentBreakdown as $row): ?>
                                    <li class="list-group-item d-flex justify-content-between">
                                        <span><?php echo htmlspecialchars($row['payment_method'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span><?php echo formatCurrency((float) $row['total']); ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4 mt-1">
            <div class="col-md-7">
                <div class="card">
                    <div class="card-header bg-dark text-white"><strong>Recent Sales</strong></div>
                    <div class="card-body p-0">
                        <table class="table table-striped mb-0">
                            <thead>
                                <tr><th>Invoice</th><th>Customer</th><th>Date</th><th>Total</th></tr>
                            </thead>
                            <tbody>
                                <?php if (empty($recentSales)): ?>
                                    <tr><td colspan="4" class="text-center text-muted py-3">No sales recorded yet.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($recentSales as $sale): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($sale['invoice_number'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo htmlspecialchars($sale['customer_name'] ?? 'Walk-in customer', ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo htmlspecialchars($sale['sale_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo formatCurrency((float) $sale['total_amount']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-md-5">
                <div class="card h-100">
                    <div class="card-header bg-secondary text-white"><strong>Recent Staff Activity</strong></div>
                    <div class="card-body">
                        <?php if (empty($recentActivities)): ?>
                            <div class="text-muted">No recent activity.</div>
                        <?php else: ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($recentActivities as $activity): ?>
                                    <li class="list-group-item">
                                        <strong><?php echo htmlspecialchars($activity['full_name'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                        <small><?php echo htmlspecialchars($activity['action'], ENT_QUOTES, 'UTF-8'); ?> / <?php echo htmlspecialchars($activity['entity'], ENT_QUOTES, 'UTF-8'); ?></small>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
        new Chart(document.getElementById('sales-chart'), {
            type: 'line',
            data: {
                labels: <?php echo json_encode(array_column($dailySales, 'sale_day'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                datasets: [{
                    label: 'Revenue',
                    data: <?php echo json_encode(array_map('floatval', array_column($dailySales, 'revenue'))); ?>,
                    borderColor: '#198754',
                    backgroundColor: 'rgba(25, 135, 84, 0.12)',
                    fill: true,
                    tension: 0.25
                }]
            },
            options: { responsive: true, maintainAspectRatio: true, scales: { y: { beginAtZero: true } } }
        });
        <?php if (!empty($paymentBreakdown)): ?>
        new Chart(document.getElementById('payment-chart'), {
            type: 'doughnut',
            data: {
                labels: <?php echo json_encode(array_column($paymentBreakdown, 'payment_method'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                datasets: [{
                    data: <?php echo json_encode(array_map('floatval', array_column($paymentBreakdown, 'total'))); ?>,
                    backgroundColor: ['#198754', '#0d6efd', '#ffc107', '#6f42c1']
                }]
            },
            options: { responsive: true, maintainAspectRatio: true }
        });
        <?php endif; ?>
    </script>
</body>
</html>
