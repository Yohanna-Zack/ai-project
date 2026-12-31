<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('inventory');
require_once __DIR__ . '/db_connect.php';

$actionMessage = '';
$actionError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_stock_quantity') {
    if (($_SESSION['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Only an administrator can update stock quantity.');
    }
    if (!verifyCsrfToken()) {
        $actionError = 'Your session expired. Please reload and try again.';
    } else {
        $stockId = filter_var($_POST['stock_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (!$stockId || $stockId < 1 || $quantity === false || $quantity < 0 || $reason === '') {
            $actionError = 'Select a stock batch, enter a valid quantity, and provide a reason.';
        } elseif (strlen($reason) > 120) {
            $actionError = 'The update reason must be 120 characters or fewer.';
        } else {
            try {
                $pdo->beginTransaction();
                $stockStmt = $pdo->prepare('SELECT id, quantity FROM stocks WHERE id = :id FOR UPDATE');
                $stockStmt->execute([':id' => $stockId]);
                $stock = $stockStmt->fetch();
                if (!$stock) {
                    throw new RuntimeException('The stock batch was not found.');
                }
                $adjustment = $quantity - (int) $stock['quantity'];
                $update = $pdo->prepare('UPDATE stocks SET quantity = :quantity WHERE id = :id');
                $update->execute([':quantity' => $quantity, ':id' => $stockId]);
                $ledger = $pdo->prepare('INSERT INTO stock_adjustments (stock_id, adjustment_quantity, reason, adjusted_by) VALUES (:stock_id, :quantity, :reason, :user_id)');
                $ledger->execute([':stock_id' => $stockId, ':quantity' => $adjustment, ':reason' => $reason, ':user_id' => (int) $_SESSION['user_id']]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'stock_quantity_updated', 'stock', $reason, (int) $stockId);
                $pdo->commit();
                $actionMessage = 'Stock quantity updated.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Stock quantity update failed: ' . $e->getMessage());
                    $actionError = 'The stock quantity could not be updated. No changes were made.';
                } else {
                    $actionError = $e->getMessage();
                }
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_price') {
    if (($_SESSION['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Only an administrator can update item prices.');
    }
    if (!verifyCsrfToken()) {
        $actionError = 'Your session expired. Please reload and try again.';
    } else {
        $medicationId = filter_var($_POST['medication_id'] ?? null, FILTER_VALIDATE_INT);
        $priceInput = trim((string) ($_POST['price'] ?? ''));
        $price = is_numeric($priceInput) ? (float) $priceInput : 0;
        if (!$medicationId || $medicationId < 1 || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $priceInput)
            || !is_finite($price) || $price <= 0 || $price > 99999999.99) {
            $actionError = 'Select an item and enter a valid price.';
        } else {
            try {
                $pdo->beginTransaction();
                $medicationStmt = $pdo->prepare('SELECT id FROM medications WHERE id = :id FOR UPDATE');
                $medicationStmt->execute([':id' => $medicationId]);
                if (!$medicationStmt->fetch()) {
                    throw new RuntimeException('The item was not found.');
                }
                $update = $pdo->prepare('UPDATE medications SET price = :price WHERE id = :id');
                $update->execute([':price' => round($price, 2), ':id' => $medicationId]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'item_price_updated', 'medication', 'Updated item price to ' . number_format($price, 2), (int) $medicationId);
                $pdo->commit();
                $actionMessage = 'Item price updated.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Item price update failed: ' . $e->getMessage());
                    $actionError = 'The item price could not be updated. No changes were made.';
                } else {
                    $actionError = $e->getMessage();
                }
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_expiry') {
    if (($_SESSION['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Only an administrator can update expiry dates.');
    }
    if (!verifyCsrfToken()) {
        $actionError = 'Your session expired. Please reload and try again.';
    } else {
        $stockId = filter_var($_POST['stock_id'] ?? null, FILTER_VALIDATE_INT);
        $expiryDate = trim((string) ($_POST['expiry_date'] ?? ''));
        $date = DateTime::createFromFormat('!Y-m-d', $expiryDate);
        $validExpiryDate = $date !== false && $date->format('Y-m-d') === $expiryDate;
        if (!$stockId || $stockId < 1 || !$validExpiryDate) {
            $actionError = 'Select a stock batch and enter a valid expiry date.';
        } else {
            try {
                $pdo->beginTransaction();
                $stockStmt = $pdo->prepare('SELECT id FROM stocks WHERE id = :id FOR UPDATE');
                $stockStmt->execute([':id' => $stockId]);
                if (!$stockStmt->fetch()) {
                    throw new RuntimeException('The stock batch was not found.');
                }
                $update = $pdo->prepare('UPDATE stocks SET expiry_date = :expiry_date WHERE id = :id');
                $update->execute([':expiry_date' => $expiryDate, ':id' => $stockId]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'stock_expiry_updated', 'stock', 'Updated expiry date to ' . $expiryDate, (int) $stockId);
                $pdo->commit();
                $actionMessage = 'Expiry date updated.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Stock expiry update failed: ' . $e->getMessage());
                    $actionError = 'The expiry date could not be updated. No changes were made.';
                } else {
                    $actionError = $e->getMessage();
                }
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'adjust_stock') {
    if (($_SESSION['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Only an administrator can adjust stock.');
    }
    if (!verifyCsrfToken()) {
        $actionError = 'Your session expired. Please reload and try again.';
    } else {
        $stockId = filter_var($_POST['stock_id'] ?? null, FILTER_VALIDATE_INT);
        $adjustment = filter_var($_POST['adjustment_quantity'] ?? null, FILTER_VALIDATE_INT);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (!$stockId || $stockId < 1 || $adjustment === false || $adjustment === 0 || $reason === '') {
            $actionError = 'Select a stock batch, enter a non-zero quantity change, and provide a reason.';
        } elseif (strlen($reason) > 120) {
            $actionError = 'The adjustment reason must be 120 characters or fewer.';
        } else {
            try {
                $pdo->beginTransaction();
                $stockStmt = $pdo->prepare('SELECT id, quantity FROM stocks WHERE id = :id FOR UPDATE');
                $stockStmt->execute([':id' => $stockId]);
                $stock = $stockStmt->fetch();
                if (!$stock || (int) $stock['quantity'] + $adjustment < 0) {
                    throw new RuntimeException('The stock batch was not found or the adjustment would make its quantity negative.');
                }
                $update = $pdo->prepare('UPDATE stocks SET quantity = quantity + :quantity WHERE id = :id');
                $update->execute([':quantity' => $adjustment, ':id' => $stockId]);
                $ledger = $pdo->prepare('INSERT INTO stock_adjustments (stock_id, adjustment_quantity, reason, adjusted_by) VALUES (:stock_id, :quantity, :reason, :user_id)');
                $ledger->execute([':stock_id' => $stockId, ':quantity' => $adjustment, ':reason' => $reason, ':user_id' => (int) $_SESSION['user_id']]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'stock_adjusted', 'stock', $reason, (int) $stockId);
                $pdo->commit();
                $actionMessage = 'Stock adjustment saved.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Stock adjustment failed: ' . $e->getMessage());
                    $actionError = 'The stock adjustment could not be saved. No changes were made.';
                } else {
                    $actionError = $e->getMessage();
                }
            }
        }
    }
}

$search = trim($_GET['search'] ?? '');
if ($search !== '') {
    $stmt = $pdo->prepare('SELECT m.id, m.name, m.brand, m.price, c.name AS category_name, m.min_stock_level, m.shelf_life_days, COALESCE(SUM(CASE WHEN s.expiry_date >= CURDATE() AND l.status = "active" THEN s.quantity ELSE 0 END), 0) AS total_stock, MIN(CASE WHEN s.expiry_date >= CURDATE() AND l.status = "active" THEN s.expiry_date END) AS next_expiry, COUNT(s.id) AS batch_count FROM medications m LEFT JOIN categories c ON c.id = m.category_id LEFT JOIN stocks s ON s.medication_id = m.id LEFT JOIN stock_locations l ON l.id = s.location_id WHERE m.name LIKE :name_search OR m.brand LIKE :brand_search GROUP BY m.id, m.name, m.brand, m.price, c.name, m.min_stock_level, m.shelf_life_days ORDER BY m.name ASC LIMIT 50');
    $stmt->execute([
        ':name_search' => '%' . $search . '%',
        ':brand_search' => '%' . $search . '%',
    ]);
    $medications = $stmt->fetchAll();
} else {
    $medications = $pdo->query('SELECT m.id, m.name, m.brand, m.price, c.name AS category_name, m.min_stock_level, m.shelf_life_days, COALESCE(SUM(CASE WHEN s.expiry_date >= CURDATE() AND l.status = "active" THEN s.quantity ELSE 0 END), 0) AS total_stock, MIN(CASE WHEN s.expiry_date >= CURDATE() AND l.status = "active" THEN s.expiry_date END) AS next_expiry, COUNT(s.id) AS batch_count FROM medications m LEFT JOIN categories c ON c.id = m.category_id LEFT JOIN stocks s ON s.medication_id = m.id LEFT JOIN stock_locations l ON l.id = s.location_id GROUP BY m.id, m.name, m.brand, m.price, c.name, m.min_stock_level, m.shelf_life_days ORDER BY m.name ASC LIMIT 100')->fetchAll();
}

$batchReport = $pdo->query('SELECT m.name, s.batch_number, s.quantity, s.expiry_date, s.shelf_life_days, l.name AS location_name, CASE WHEN s.expiry_date < CURDATE() THEN "Expired" WHEN s.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY) THEN "Expiring Soon" WHEN COALESCE(available_stock.quantity, 0) <= m.min_stock_level THEN "Low Stock" ELSE "Healthy" END AS stock_status FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id LEFT JOIN (SELECT s2.medication_id, SUM(s2.quantity) AS quantity FROM stocks s2 JOIN stock_locations l2 ON l2.id = s2.location_id AND l2.status = "active" WHERE s2.expiry_date >= CURDATE() GROUP BY s2.medication_id) available_stock ON available_stock.medication_id = m.id ORDER BY l.name, m.name ASC, s.expiry_date ASC LIMIT 100')->fetchAll();
$stockBatches = $pdo->query('SELECT s.id, s.batch_number, s.quantity, s.expiry_date, m.name, l.name AS location_name FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id ORDER BY l.name, m.name, s.expiry_date')->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Medications</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .inventory-toolbar .btn { white-space: nowrap; }
        .inventory-card-header { background: #212529; color: #fff; }
        .inventory-table th { white-space: nowrap; }
        .inventory-table td { vertical-align: middle; }
    </style>
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <main class="container py-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
            <h1 class="h2 mb-0">Medication Inventory</h1>
            <div class="btn-group inventory-toolbar">
                <a href="add_medication.php" class="btn btn-primary">Add Medicine</a>
                <?php if (($_SESSION['role'] ?? '') === 'admin'): ?><a href="locations.php" class="btn btn-outline-warning">Locations / Transfers</a><?php endif; ?>
                <a href="alerts.php" class="btn btn-warning">Alerts</a>
                <a href="<?php echo ($_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'staff_dashboard.php'; ?>" class="btn btn-secondary">Dashboard</a>
            </div>
        </div>

        <form method="GET" class="row g-2 mb-4">
            <div class="col-md-10">
                <input type="text" name="search" class="form-control" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search medication by name or brand">
            </div>
            <div class="col-md-2 d-grid">
                <button type="submit" class="btn btn-outline-primary">Search</button>
            </div>
        </form>

        <?php if ($actionMessage !== ''): ?><div class="alert alert-success"><?php echo htmlspecialchars($actionMessage, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="alert alert-danger"><?php echo htmlspecialchars($actionError, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

        <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-dark text-white"><strong>Authorised Stock Adjustment</strong></div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="adjust_stock">
                        <div class="col-md-5"><label class="form-label" for="stock_id">Batch</label><select class="form-select" id="stock_id" name="stock_id" required><option value="">Select a batch</option><?php foreach ($stockBatches as $batch): ?><option value="<?php echo (int) $batch['id']; ?>"><?php echo htmlspecialchars($batch['location_name'] . ' / ' . $batch['name'] . ' / ' . $batch['batch_number'] . ' (qty ' . $batch['quantity'] . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-3"><label class="form-label" for="adjustment_quantity">Quantity change (+/-)</label><input class="form-control" type="number" id="adjustment_quantity" name="adjustment_quantity" step="1" required></div>
                        <div class="col-md-4"><label class="form-label" for="reason">Reason</label><input class="form-control" id="reason" name="reason" maxlength="120" required></div>
                        <div class="col-12"><button class="btn btn-warning" type="submit">Record Adjustment</button></div>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-dark text-white"><strong>Update Item Quantity</strong></div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_stock_quantity">
                        <div class="col-md-5"><label class="form-label" for="update_stock_id">Batch</label><select class="form-select" id="update_stock_id" name="stock_id" required><option value="">Select a batch</option><?php foreach ($stockBatches as $batch): ?><option value="<?php echo (int) $batch['id']; ?>"><?php echo htmlspecialchars($batch['location_name'] . ' / ' . $batch['name'] . ' / ' . $batch['batch_number'] . ' (qty ' . $batch['quantity'] . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-3"><label class="form-label" for="update_quantity">Quantity</label><input class="form-control" type="number" id="update_quantity" name="quantity" min="0" step="1" required></div>
                        <div class="col-md-4"><label class="form-label" for="update_quantity_reason">Reason</label><input class="form-control" id="update_quantity_reason" name="reason" maxlength="120" required></div>
                        <div class="col-12"><button class="btn btn-warning" type="submit">Update Quantity</button></div>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-dark text-white"><strong>Update Item Price</strong></div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_price">
                        <div class="col-md-6"><label class="form-label" for="update_medication_id">Item</label><select class="form-select" id="update_medication_id" name="medication_id" required><option value="">Select item</option><?php foreach ($medications as $med): ?><option value="<?php echo (int) $med['id']; ?>"><?php echo htmlspecialchars($med['name'] . ($med['brand'] ? ' / ' . $med['brand'] : '') . ' ($' . number_format((float) $med['price'], 2) . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-4"><label class="form-label" for="update_price">Price ($)</label><input class="form-control" type="number" id="update_price" name="price" min="0.01" max="99999999.99" step="0.01" required></div>
                        <div class="col-md-2 d-flex align-items-end"><button class="btn btn-warning w-100" type="submit">Update Price</button></div>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-dark text-white"><strong>Update Expiry Date</strong></div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_expiry">
                        <div class="col-md-8"><label class="form-label" for="update_expiry_stock_id">Batch</label><select class="form-select" id="update_expiry_stock_id" name="stock_id" required><option value="">Select a batch</option><?php foreach ($stockBatches as $batch): ?><option value="<?php echo (int) $batch['id']; ?>"><?php echo htmlspecialchars($batch['location_name'] . ' / ' . $batch['name'] . ' / ' . $batch['batch_number'] . ' (expires ' . $batch['expiry_date'] . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-4"><label class="form-label" for="update_expiry_date">Expiry Date</label><input class="form-control" type="date" id="update_expiry_date" name="expiry_date" required></div>
                        <div class="col-12"><button class="btn btn-warning" type="submit">Update Expiry Date</button></div>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <div class="card shadow-sm mb-4">
            <div class="table-responsive">
                <table class="table table-striped table-hover mb-0 inventory-table">
                    <thead class="table-dark">
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Brand</th>
                            <th>Category</th>
                            <th>Price</th>
                            <th>Total Stock</th>
                            <th>Reorder Level</th>
                            <th>Next Expiry</th>
                            <th>Batches</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($medications)): ?>
                            <tr><td colspan="9" class="text-center text-muted py-4">No medication records found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($medications as $med): ?>
                                <tr>
                                    <td><?php echo (int) $med['id']; ?></td>
                                    <td><?php echo htmlspecialchars($med['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($med['brand'] ?? 'Generic', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($med['category_name'] ?? 'Uncategorized', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>$<?php echo number_format((float) $med['price'], 2); ?></td>
                                    <td><?php echo (int) $med['total_stock']; ?></td>
                                    <td><?php echo (int) ($med['min_stock_level'] ?? 0); ?></td>
                                    <td><?php echo !empty($med['next_expiry']) ? htmlspecialchars($med['next_expiry'], ENT_QUOTES, 'UTF-8') : '—'; ?></td>
                                    <td><?php echo (int) ($med['batch_count'] ?? 0); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">
                <strong>Batch-Level Stock Report</strong>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-striped mb-0 inventory-table">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th>Location</th>
                            <th>Batch</th>
                            <th>Expiry</th>
                            <th>Qty</th>
                            <th>Shelf Life</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($batchReport)): ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">No batch stock records available.</td></tr>
                        <?php else: ?>
                            <?php foreach ($batchReport as $batch): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($batch['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($batch['location_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($batch['batch_number'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($batch['expiry_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo (int) $batch['quantity']; ?></td>
                                    <td><?php echo (int) ($batch['shelf_life_days'] ?? 0); ?> days</td>
                                    <td>
                                        <?php
                                        $statusClass = 'bg-secondary';
                                        if ($batch['stock_status'] === 'Expired') { $statusClass = 'bg-danger'; }
                                        elseif ($batch['stock_status'] === 'Expiring Soon') { $statusClass = 'bg-warning text-dark'; }
                                        elseif ($batch['stock_status'] === 'Low Stock') { $statusClass = 'bg-warning text-dark'; }
                                        else { $statusClass = 'bg-success'; }
                                        ?>
                                        <span class="badge <?php echo $statusClass; ?>"><?php echo htmlspecialchars($batch['stock_status'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</body>
</html>
