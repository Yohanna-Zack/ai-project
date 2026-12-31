<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin']);
requirePermission('inventory');
require_once __DIR__ . '/db_connect.php';

$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } elseif (($_POST['action'] ?? '') === 'create_location') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $code = strtoupper(trim((string) ($_POST['location_code'] ?? '')));
        if ($name === '' || strlen($name) > 100 || !preg_match('/^[A-Z0-9][A-Z0-9_-]{1,29}$/', $code)) {
            $error = 'Enter a location name and a 2–30 character code using letters, numbers, hyphens, or underscores.';
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO stock_locations (name, location_code) VALUES (:name, :code)');
                $stmt->execute([':name' => $name, ':code' => $code]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'location_created', 'stock_location', $name . ' (' . $code . ')', (int) $pdo->lastInsertId());
                $message = 'Stock location created.';
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $error = 'That location name or code is already in use.';
                } else {
                    error_log('Stock location creation failed: ' . $e->getMessage());
                    $error = 'The location could not be saved.';
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'set_default' || ($_POST['action'] ?? '') === 'toggle_location') {
        $locationId = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$locationId || $locationId < 1) {
            $error = 'Select a valid stock location.';
        } else {
            try {
                $pdo->beginTransaction();
                $locationStmt = $pdo->prepare('SELECT id, name, status, is_default FROM stock_locations WHERE id = :id FOR UPDATE');
                $locationStmt->execute([':id' => $locationId]);
                $location = $locationStmt->fetch();
                if (!$location) {
                    throw new RuntimeException('The selected location was not found.');
                }
                if (($_POST['action'] ?? '') === 'set_default') {
                    if ($location['status'] !== 'active') {
                        throw new RuntimeException('Only active locations can be the default.');
                    }
                    $pdo->exec('UPDATE stock_locations SET is_default = 0');
                    $setDefault = $pdo->prepare('UPDATE stock_locations SET is_default = 1 WHERE id = :id');
                    $setDefault->execute([':id' => $locationId]);
                    logActivity($pdo, (int) $_SESSION['user_id'], 'location_default_changed', 'stock_location', $location['name'], $locationId);
                    $message = $location['name'] . ' is now the default stock location.';
                } elseif ($location['status'] === 'inactive') {
                    $activate = $pdo->prepare('UPDATE stock_locations SET status = "active" WHERE id = :id');
                    $activate->execute([':id' => $locationId]);
                    logActivity($pdo, (int) $_SESSION['user_id'], 'location_activated', 'stock_location', $location['name'], $locationId);
                    $message = $location['name'] . ' activated.';
                } else {
                    if ((int) $location['is_default'] === 1) {
                        throw new RuntimeException('Choose another default location before deactivating this one.');
                    }
                    $stockCount = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM stocks WHERE location_id = :id');
                    $stockCount->execute([':id' => $locationId]);
                    if ((int) $stockCount->fetchColumn() > 0) {
                        throw new RuntimeException('Move or adjust all remaining stock before deactivating this location.');
                    }
                    $deactivate = $pdo->prepare('UPDATE stock_locations SET status = "inactive" WHERE id = :id');
                    $deactivate->execute([':id' => $locationId]);
                    logActivity($pdo, (int) $_SESSION['user_id'], 'location_deactivated', 'stock_location', $location['name'], $locationId);
                    $message = $location['name'] . ' deactivated.';
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Stock location update failed: ' . $e->getMessage());
                    $error = 'The location could not be updated.';
                } else {
                    $error = $e->getMessage();
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'transfer_stock') {
        $token = strtolower(trim((string) ($_POST['submission_token'] ?? '')));
        $sourceId = filter_var($_POST['source_location_id'] ?? null, FILTER_VALIDATE_INT);
        $destinationId = filter_var($_POST['destination_location_id'] ?? null, FILTER_VALIDATE_INT);
        $stockId = filter_var($_POST['stock_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || !$sourceId || !$destinationId || !$stockId || !$quantity
            || $sourceId < 1 || $destinationId < 1 || $stockId < 1 || $quantity < 1 || $sourceId === $destinationId) {
            $error = 'Choose different source and destination locations, a stock batch, and a valid quantity.';
        } else {
            try {
                $pdo->beginTransaction();
                $duplicate = $pdo->prepare('SELECT id FROM stock_transfers WHERE submission_token = :token LIMIT 1');
                $duplicate->execute([':token' => $token]);
                if ($duplicate->fetchColumn()) {
                    $pdo->rollBack();
                    $message = 'This transfer was already recorded.';
                } else {
                    $locationStmt = $pdo->prepare('SELECT id, status FROM stock_locations WHERE id IN (:source, :destination) FOR UPDATE');
                    $locationStmt->execute([':source' => $sourceId, ':destination' => $destinationId]);
                    $locations = $locationStmt->fetchAll(PDO::FETCH_KEY_PAIR);
                    if (count($locations) !== 2 || $locations[$sourceId] !== 'active' || $locations[$destinationId] !== 'active') {
                        throw new RuntimeException('Both source and destination locations must be active.');
                    }

                    $sourceStmt = $pdo->prepare('SELECT s.* FROM stocks s WHERE s.id = :stock_id AND s.location_id = :location_id FOR UPDATE');
                    $sourceStmt->execute([':stock_id' => $stockId, ':location_id' => $sourceId]);
                    $source = $sourceStmt->fetch();
                    if (!$source || (int) $source['quantity'] < $quantity || $source['expiry_date'] < date('Y-m-d')) {
                        throw new RuntimeException('The source batch is unavailable, expired, or has insufficient stock.');
                    }

                    $destinationStmt = $pdo->prepare('SELECT id, quantity, expiry_date, unit_cost FROM stocks WHERE location_id = :location_id AND batch_number = :batch_number FOR UPDATE');
                    $destinationStmt->execute([':location_id' => $destinationId, ':batch_number' => $source['batch_number']]);
                    $destination = $destinationStmt->fetch();
                    if ($destination && ($destination['expiry_date'] !== $source['expiry_date']
                        || (int) round((float) $destination['unit_cost'] * 100) !== (int) round((float) $source['unit_cost'] * 100))) {
                        throw new RuntimeException('The destination already has this batch with conflicting expiry or unit-cost data.');
                    }

                    $reference = 'TRF-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));
                    $transferStmt = $pdo->prepare('INSERT INTO stock_transfers (reference_number, submission_token, source_location_id, destination_location_id, transferred_by) VALUES (:reference, :token, :source, :destination, :user_id)');
                    $transferStmt->execute([
                        ':reference' => $reference,
                        ':token' => $token,
                        ':source' => $sourceId,
                        ':destination' => $destinationId,
                        ':user_id' => (int) $_SESSION['user_id'],
                    ]);
                    $transferId = (int) $pdo->lastInsertId();

                    $sourceUpdate = $pdo->prepare('UPDATE stocks SET quantity = quantity - :quantity WHERE id = :id AND quantity >= :required');
                    $sourceUpdate->execute([':quantity' => $quantity, ':id' => $stockId, ':required' => $quantity]);
                    if ($sourceUpdate->rowCount() !== 1) {
                        throw new RuntimeException('Stock availability changed. Reload and retry the transfer.');
                    }

                    if ($destination) {
                        $destinationStockId = (int) $destination['id'];
                        $destinationUpdate = $pdo->prepare('UPDATE stocks SET quantity = quantity + :quantity WHERE id = :id');
                        $destinationUpdate->execute([':quantity' => $quantity, ':id' => $destinationStockId]);
                    } else {
                        $destinationInsert = $pdo->prepare('INSERT INTO stocks (medication_id, location_id, batch_number, quantity, unit_cost, expiry_date, manufactured_date, shelf_life_days) VALUES (:medication_id, :location_id, :batch_number, :quantity, :unit_cost, :expiry_date, :manufactured_date, :shelf_life_days)');
                        $destinationInsert->execute([
                            ':medication_id' => (int) $source['medication_id'],
                            ':location_id' => $destinationId,
                            ':batch_number' => $source['batch_number'],
                            ':quantity' => $quantity,
                            ':unit_cost' => $source['unit_cost'],
                            ':expiry_date' => $source['expiry_date'],
                            ':manufactured_date' => $source['manufactured_date'],
                            ':shelf_life_days' => $source['shelf_life_days'],
                        ]);
                        $destinationStockId = (int) $pdo->lastInsertId();
                    }

                    $itemStmt = $pdo->prepare('INSERT INTO stock_transfer_items (transfer_id, source_stock_id, destination_stock_id, medication_id, quantity) VALUES (:transfer_id, :source_stock_id, :destination_stock_id, :medication_id, :quantity)');
                    $itemStmt->execute([
                        ':transfer_id' => $transferId,
                        ':source_stock_id' => $stockId,
                        ':destination_stock_id' => $destinationStockId,
                        ':medication_id' => (int) $source['medication_id'],
                        ':quantity' => $quantity,
                    ]);
                    logActivity($pdo, (int) $_SESSION['user_id'], 'stock_transferred', 'stock_transfer', $reference . ': ' . $quantity . ' units moved', $transferId);
                    $pdo->commit();
                    $message = 'Transfer ' . $reference . ' completed.';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Stock transfer failed: ' . $e->getMessage());
                    $error = 'The transfer could not be saved. No stock was moved.';
                } else {
                    $error = $e->getMessage();
                }
            }
        }
    } else {
        $error = 'Unknown stock-location action.';
    }
}

$locations = $pdo->query('SELECT id, name, location_code, is_default, status FROM stock_locations ORDER BY is_default DESC, name')->fetchAll();
$activeLocations = array_values(array_filter($locations, function ($location) {
    return $location['status'] === 'active';
}));
$stockOptions = $pdo->query('SELECT s.id, s.location_id, s.batch_number, s.quantity, s.expiry_date, m.name, l.name AS location_name FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id WHERE s.quantity > 0 AND s.expiry_date >= CURDATE() ORDER BY l.name, m.name, s.expiry_date')->fetchAll();
$transferHistory = $pdo->query('SELECT t.reference_number, t.created_at, source.name AS source_name, destination.name AS destination_name, u.full_name AS staff_name, GROUP_CONCAT(CONCAT(m.name, " × ", ti.quantity) ORDER BY m.name SEPARATOR ", ") AS items FROM stock_transfers t JOIN stock_locations source ON source.id = t.source_location_id JOIN stock_locations destination ON destination.id = t.destination_location_id JOIN users u ON u.id = t.transferred_by JOIN stock_transfer_items ti ON ti.transfer_id = t.id JOIN medications m ON m.id = ti.medication_id GROUP BY t.id ORDER BY t.created_at DESC LIMIT 20')->fetchAll();
$transferToken = bin2hex(random_bytes(32));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stock Locations and Transfers</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <h1 class="h2 mb-0">Stock Locations</h1>
        <a class="btn btn-outline-secondary" href="admin_dashboard.php">Dashboard</a>
    </div>
    <?php if ($message !== ''): ?><div class="alert alert-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <div class="row g-4 mb-4">
        <section class="col-lg-5">
            <div class="card shadow-sm h-100">
                <div class="card-header"><strong>Add a location</strong></div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="create_location">
                        <div class="col-12"><label class="form-label" for="name">Name</label><input class="form-control" id="name" name="name" maxlength="100" required></div>
                        <div class="col-12"><label class="form-label" for="location_code">Code</label><input class="form-control text-uppercase" id="location_code" name="location_code" minlength="2" maxlength="30" pattern="[A-Za-z0-9][A-Za-z0-9_-]{1,29}" required></div>
                        <div class="col-12"><button class="btn btn-primary" type="submit">Add Location</button></div>
                    </form>
                </div>
            </div>
        </section>
        <section class="col-lg-7">
            <div class="card shadow-sm h-100">
                <div class="card-header"><strong>Transfer a batch</strong></div>
                <div class="card-body">
                    <?php if (count($activeLocations) < 2): ?>
                        <p class="text-muted mb-0">Add a second active location to enable stock transfers.</p>
                    <?php else: ?>
                        <form method="post" class="row g-3">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="transfer_stock">
                            <input type="hidden" name="submission_token" value="<?php echo htmlspecialchars($transferToken, ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="col-md-6"><label class="form-label" for="source_location_id">From</label><select class="form-select" id="source_location_id" name="source_location_id" required><option value="">Select source</option><?php foreach ($activeLocations as $location): ?><option value="<?php echo (int) $location['id']; ?>"><?php echo htmlspecialchars($location['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                            <div class="col-md-6"><label class="form-label" for="destination_location_id">To</label><select class="form-select" id="destination_location_id" name="destination_location_id" required><option value="">Select destination</option><?php foreach ($activeLocations as $location): ?><option value="<?php echo (int) $location['id']; ?>"><?php echo htmlspecialchars($location['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                            <div class="col-md-8"><label class="form-label" for="stock_id">Batch</label><select class="form-select" id="stock_id" name="stock_id" required><option value="">Select a source batch</option><?php foreach ($stockOptions as $stock): ?><option value="<?php echo (int) $stock['id']; ?>" data-location="<?php echo (int) $stock['location_id']; ?>"><?php echo htmlspecialchars($stock['location_name'] . ' / ' . $stock['name'] . ' / ' . $stock['batch_number'] . ' (qty ' . $stock['quantity'] . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                            <div class="col-md-4"><label class="form-label" for="quantity">Quantity</label><input class="form-control" type="number" id="quantity" name="quantity" min="1" step="1" required></div>
                            <div class="col-12"><button class="btn btn-warning" type="submit">Transfer Stock</button></div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </div>
    <section class="card shadow-sm mb-4">
        <div class="card-header"><strong>Locations</strong></div>
        <div class="table-responsive"><table class="table table-striped align-middle mb-0"><thead><tr><th>Name</th><th>Code</th><th>Status</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($locations as $location): ?><tr><td><?php echo htmlspecialchars($location['name'], ENT_QUOTES, 'UTF-8'); ?><?php if ((int) $location['is_default'] === 1): ?> <span class="badge text-bg-primary">Default</span><?php endif; ?></td><td><?php echo htmlspecialchars($location['location_code'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars(ucfirst($location['status']), ENT_QUOTES, 'UTF-8'); ?></td><td class="d-flex gap-2">
            <?php if ($location['status'] === 'active' && (int) $location['is_default'] !== 1): ?><form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="set_default"><input type="hidden" name="location_id" value="<?php echo (int) $location['id']; ?>"><button class="btn btn-sm btn-outline-primary" type="submit">Set default</button></form><?php endif; ?>
            <?php if ((int) $location['is_default'] !== 1): ?><form method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="toggle_location"><input type="hidden" name="location_id" value="<?php echo (int) $location['id']; ?>"><button class="btn btn-sm btn-outline-<?php echo $location['status'] === 'active' ? 'danger' : 'success'; ?>" type="submit"><?php echo $location['status'] === 'active' ? 'Deactivate' : 'Activate'; ?></button></form><?php endif; ?>
        </td></tr><?php endforeach; ?>
        </tbody></table></div>
    </section>
    <section class="card shadow-sm">
        <div class="card-header"><strong>Recent Transfers</strong></div>
        <div class="table-responsive"><table class="table table-striped mb-0"><thead><tr><th>Reference</th><th>Date</th><th>From</th><th>To</th><th>Items</th><th>Staff</th></tr></thead><tbody>
        <?php if (!$transferHistory): ?><tr><td colspan="6" class="text-center text-muted">No transfers recorded.</td></tr><?php endif; ?>
        <?php foreach ($transferHistory as $transfer): ?><tr><td><?php echo htmlspecialchars($transfer['reference_number'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($transfer['created_at'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($transfer['source_name'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($transfer['destination_name'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($transfer['items'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($transfer['staff_name'], ENT_QUOTES, 'UTF-8'); ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </section>
</main>
<script>
const sourceSelect = document.getElementById('source_location_id');
const destinationSelect = document.getElementById('destination_location_id');
const stockSelect = document.getElementById('stock_id');
if (sourceSelect && destinationSelect && stockSelect) {
    const filterBatches = () => {
        const sourceId = sourceSelect.value;
        Array.from(stockSelect.options).forEach(option => {
            if (!option.value) return;
            option.hidden = sourceId !== '' && option.dataset.location !== sourceId;
        });
        if (stockSelect.selectedOptions.length && stockSelect.selectedOptions[0].hidden) stockSelect.value = '';
        Array.from(destinationSelect.options).forEach(option => {
            if (!option.value) return;
            option.disabled = option.value === sourceId;
        });
        if (destinationSelect.value === sourceId) destinationSelect.value = '';
    };
    sourceSelect.addEventListener('change', filterBatches);
    destinationSelect.addEventListener('change', filterBatches);
}
</script>
</body>
</html>
