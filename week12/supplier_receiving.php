<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin']);
requirePermission('inventory');
require_once __DIR__ . '/db_connect.php';

function validReceivingDate(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } elseif (($_POST['action'] ?? '') === 'create_supplier') {
        $name = trim((string) ($_POST['supplier_name'] ?? ''));
        $email = trim((string) ($_POST['supplier_email'] ?? ''));
        $phone = trim((string) ($_POST['supplier_phone'] ?? ''));
        if ($name === '' || strlen($name) > 150 || strlen($email) > 150 || strlen($phone) > 40
            || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            $error = 'Enter a supplier name and valid contact details.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('INSERT INTO suppliers (name, email, phone) VALUES (:name, :email, :phone)');
                $stmt->execute([':name' => $name, ':email' => $email !== '' ? $email : null, ':phone' => $phone !== '' ? $phone : null]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'supplier_created', 'supplier', $name, (int) $pdo->lastInsertId());
                $pdo->commit();
                $message = 'Supplier created.';
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e->getCode() === '23000') {
                    $error = 'A supplier with that name already exists.';
                } else {
                    error_log('Supplier creation failed: ' . $e->getMessage());
                    $error = 'The supplier could not be saved.';
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'receive_purchase') {
        $token = strtolower(trim((string) ($_POST['submission_token'] ?? '')));
        $supplierId = filter_var($_POST['supplier_id'] ?? null, FILTER_VALIDATE_INT);
        $locationId = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT);
        $postedItems = $_POST['items'] ?? [];
        $items = [];
        $seenBatches = [];
        $totalCents = 0;

        if (!preg_match('/^[a-f0-9]{64}$/', $token) || !$supplierId || !$locationId
            || $supplierId < 1 || $locationId < 1 || !is_array($postedItems)) {
            $error = 'Select a supplier and stock location.';
        } else {
            foreach ($postedItems as $row) {
                if (!is_array($row)) {
                    $error = 'Invalid purchase line.';
                    break;
                }
                $medicationRaw = trim((string) ($row['medication_id'] ?? ''));
                $batchNumber = trim((string) ($row['batch_number'] ?? ''));
                $quantityRaw = trim((string) ($row['quantity'] ?? ''));
                $unitCostRaw = trim((string) ($row['unit_cost'] ?? ''));
                $expiryDate = trim((string) ($row['expiry_date'] ?? ''));
                if ($medicationRaw === '' && $batchNumber === '' && $quantityRaw === '' && $unitCostRaw === '' && $expiryDate === '') {
                    continue;
                }
                $medicationId = filter_var($medicationRaw, FILTER_VALIDATE_INT);
                $quantity = filter_var($quantityRaw, FILTER_VALIDATE_INT);
                if (!$medicationId || $medicationId < 1 || $batchNumber === '' || strlen($batchNumber) > 50
                    || !$quantity || $quantity < 1 || $quantity > 4294967295
                    || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $unitCostRaw)
                    || !is_numeric($unitCostRaw) || !is_finite((float) $unitCostRaw) || (float) $unitCostRaw < 0 || (float) $unitCostRaw > 99999999.99
                    || !validReceivingDate($expiryDate) || $expiryDate < date('Y-m-d')) {
                    $error = 'Each purchase line needs a product, batch, positive quantity, valid unit cost, and unexpired batch date.';
                    break;
                }
                $unitCostCents = (int) round((float) $unitCostRaw * 100);
                $batchKey = $medicationId . ':' . strtolower($batchNumber);
                if (isset($seenBatches[$batchKey])) {
                    $error = 'A batch may appear only once per product in each receipt.';
                    break;
                }
                $seenBatches[$batchKey] = true;
                $lineCents = $unitCostCents * $quantity;
                if ($lineCents > 999999999999) {
                    $error = 'A purchase line exceeds the supported amount.';
                    break;
                }
                $totalCents += $lineCents;
                $items[] = [
                    'medication_id' => $medicationId,
                    'batch_number' => $batchNumber,
                    'quantity' => $quantity,
                    'unit_cost' => $unitCostCents / 100,
                    'line_total' => $lineCents / 100,
                    'expiry_date' => $expiryDate,
                ];
            }
            if ($error === '' && !$items) {
                $error = 'Add at least one purchase line.';
            }
            if ($error === '' && $totalCents > 999999999999) {
                $error = 'The receipt total exceeds the supported amount.';
            }
        }

        if ($error === '') {
            try {
                $pdo->beginTransaction();
                $duplicate = $pdo->prepare('SELECT id FROM purchases WHERE submission_token = :token LIMIT 1');
                $duplicate->execute([':token' => $token]);
                if ($duplicate->fetchColumn()) {
                    $pdo->rollBack();
                    $message = 'This supplier receipt was already recorded.';
                } else {
                    $supplierStmt = $pdo->prepare('SELECT id FROM suppliers WHERE id = :id AND status = "active" FOR UPDATE');
                    $supplierStmt->execute([':id' => $supplierId]);
                    $locationStmt = $pdo->prepare('SELECT id FROM stock_locations WHERE id = :id AND status = "active" FOR UPDATE');
                    $locationStmt->execute([':id' => $locationId]);
                    if (!$supplierStmt->fetchColumn() || !$locationStmt->fetchColumn()) {
                        throw new RuntimeException('The selected supplier or location is inactive.');
                    }

                    $reference = 'PO-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));
                    $purchaseStmt = $pdo->prepare('INSERT INTO purchases (reference_number, submission_token, supplier_id, location_id, received_by, total_cost) VALUES (:reference, :token, :supplier_id, :location_id, :user_id, :total_cost)');
                    $purchaseStmt->execute([
                        ':reference' => $reference,
                        ':token' => $token,
                        ':supplier_id' => $supplierId,
                        ':location_id' => $locationId,
                        ':user_id' => (int) $_SESSION['user_id'],
                        ':total_cost' => $totalCents / 100,
                    ]);
                    $purchaseId = (int) $pdo->lastInsertId();
                    $stockLookup = $pdo->prepare('SELECT id, medication_id, quantity, expiry_date, unit_cost FROM stocks WHERE location_id = :location_id AND batch_number = :batch_number FOR UPDATE');
                    $stockUpdate = $pdo->prepare('UPDATE stocks SET quantity = quantity + :quantity WHERE id = :id');
                    $stockInsert = $pdo->prepare('INSERT INTO stocks (medication_id, location_id, batch_number, quantity, unit_cost, expiry_date) VALUES (:medication_id, :location_id, :batch_number, :quantity, :unit_cost, :expiry_date)');
                    $itemInsert = $pdo->prepare('INSERT INTO purchase_items (purchase_id, medication_id, stock_id, batch_number, quantity, unit_cost, line_total) VALUES (:purchase_id, :medication_id, :stock_id, :batch_number, :quantity, :unit_cost, :line_total)');
                    $adjustmentInsert = $pdo->prepare('INSERT INTO stock_adjustments (stock_id, adjustment_quantity, reason, adjusted_by) VALUES (:stock_id, :quantity, :reason, :user_id)');
                    foreach ($items as $item) {
                        $stockLookup->execute([':location_id' => $locationId, ':batch_number' => $item['batch_number']]);
                        $stock = $stockLookup->fetch();
                        if ($stock && ((int) $stock['medication_id'] !== $item['medication_id']
                            || $stock['expiry_date'] !== $item['expiry_date']
                            || (int) round((float) $stock['unit_cost'] * 100) !== (int) round($item['unit_cost'] * 100))) {
                            throw new RuntimeException('Batch ' . $item['batch_number'] . ' already exists at this location with conflicting product, expiry, or unit cost.');
                        }
                        if ($stock) {
                            $stockId = (int) $stock['id'];
                            $stockUpdate->execute([':quantity' => $item['quantity'], ':id' => $stockId]);
                        } else {
                            $stockInsert->execute([
                                ':medication_id' => $item['medication_id'],
                                ':location_id' => $locationId,
                                ':batch_number' => $item['batch_number'],
                                ':quantity' => $item['quantity'],
                                ':unit_cost' => $item['unit_cost'],
                                ':expiry_date' => $item['expiry_date'],
                            ]);
                            $stockId = (int) $pdo->lastInsertId();
                        }
                        $itemInsert->execute([
                            ':purchase_id' => $purchaseId,
                            ':medication_id' => $item['medication_id'],
                            ':stock_id' => $stockId,
                            ':batch_number' => $item['batch_number'],
                            ':quantity' => $item['quantity'],
                            ':unit_cost' => $item['unit_cost'],
                            ':line_total' => $item['line_total'],
                        ]);
                        $adjustmentInsert->execute([
                            ':stock_id' => $stockId,
                            ':quantity' => $item['quantity'],
                            ':reason' => 'Supplier receipt ' . $reference,
                            ':user_id' => (int) $_SESSION['user_id'],
                        ]);
                    }
                    logActivity($pdo, (int) $_SESSION['user_id'], 'supplier_receipt', 'purchase', $reference . ' total ' . number_format($totalCents / 100, 2), $purchaseId);
                    $pdo->commit();
                    $message = 'Supplier receipt ' . $reference . ' saved.';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Supplier receipt failed: ' . $e->getMessage());
                    $error = 'The receipt could not be saved. No stock or purchase changes were made.';
                } else {
                    $error = $e->getMessage();
                }
            }
        }
    } else {
        $error = 'Unknown supplier-receiving action.';
    }
}

$suppliers = $pdo->query('SELECT id, name, email, phone FROM suppliers WHERE status = "active" ORDER BY name')->fetchAll();
$locations = $pdo->query('SELECT id, name, is_default FROM stock_locations WHERE status = "active" ORDER BY is_default DESC, name')->fetchAll();
$medications = $pdo->query('SELECT id, name, brand FROM medications ORDER BY name')->fetchAll();
$recentPurchases = $pdo->query('SELECT p.reference_number, p.created_at, s.name AS supplier_name, l.name AS location_name, p.total_cost, u.full_name FROM purchases p JOIN suppliers s ON s.id = p.supplier_id JOIN stock_locations l ON l.id = p.location_id JOIN users u ON u.id = p.received_by ORDER BY p.created_at DESC LIMIT 20')->fetchAll();
$defaultLocationId = 0;
foreach ($locations as $location) {
    if ((int) $location['is_default'] === 1) {
        $defaultLocationId = (int) $location['id'];
        break;
    }
}
$submissionToken = bin2hex(random_bytes(32));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Supplier Receiving</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4"><h1 class="h2 mb-0">Supplier Receiving</h1><a href="admin_dashboard.php" class="btn btn-outline-secondary">Dashboard</a></div>
    <?php if ($message !== ''): ?><div class="alert alert-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <div class="row g-4 mb-4">
        <section class="col-lg-4">
            <div class="card shadow-sm">
                <div class="card-header"><strong>Add Supplier</strong></div>
                <div class="card-body">
                    <form method="post" class="vstack gap-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="create_supplier">
                        <div><label class="form-label" for="supplier_name">Name</label><input class="form-control" id="supplier_name" name="supplier_name" maxlength="150" required></div>
                        <div><label class="form-label" for="supplier_email">Email</label><input class="form-control" type="email" id="supplier_email" name="supplier_email" maxlength="150"></div>
                        <div><label class="form-label" for="supplier_phone">Phone</label><input class="form-control" id="supplier_phone" name="supplier_phone" maxlength="40"></div>
                        <button class="btn btn-outline-primary" type="submit">Save Supplier</button>
                    </form>
                </div>
            </div>
        </section>
        <section class="col-lg-8">
            <div class="card shadow-sm">
                <div class="card-header"><strong>Receive Stock</strong></div>
                <div class="card-body">
                    <?php if (!$suppliers || !$locations || !$medications): ?>
                        <div class="alert alert-warning mb-0">Add an active supplier, location, and medication before receiving stock.</div>
                    <?php else: ?>
                        <form method="post" id="purchase-form">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="receive_purchase">
                            <input type="hidden" name="submission_token" value="<?php echo htmlspecialchars($submissionToken, ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="row g-3 mb-3">
                                <div class="col-md-6"><label class="form-label" for="supplier_id">Supplier</label><select class="form-select" id="supplier_id" name="supplier_id" required><option value="">Select supplier</option><?php foreach ($suppliers as $supplier): ?><option value="<?php echo (int) $supplier['id']; ?>"><?php echo htmlspecialchars($supplier['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                                <div class="col-md-6"><label class="form-label" for="location_id">Receiving location</label><select class="form-select" id="location_id" name="location_id" required><option value="">Select location</option><?php foreach ($locations as $location): ?><option value="<?php echo (int) $location['id']; ?>" <?php echo (int) $location['id'] === $defaultLocationId ? 'selected' : ''; ?>><?php echo htmlspecialchars($location['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="h5 mb-0">Receipt lines</h2><button class="btn btn-sm btn-outline-primary" type="button" id="add-line">Add line</button></div>
                            <div id="purchase-lines"></div>
                            <button class="btn btn-success mt-3" type="submit">Receive Purchase</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </div>
    <section class="card shadow-sm">
        <div class="card-header"><strong>Recent Receipts</strong></div>
        <div class="table-responsive"><table class="table table-striped mb-0"><thead><tr><th>Reference</th><th>Date</th><th>Supplier</th><th>Location</th><th>Total cost</th><th>Received by</th></tr></thead><tbody>
        <?php if (!$recentPurchases): ?><tr><td colspan="6" class="text-center text-muted">No supplier receipts yet.</td></tr><?php endif; ?>
        <?php foreach ($recentPurchases as $purchase): ?><tr><td><?php echo htmlspecialchars($purchase['reference_number'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($purchase['created_at'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($purchase['supplier_name'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($purchase['location_name'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo formatCurrency((float) $purchase['total_cost']); ?></td><td><?php echo htmlspecialchars($purchase['full_name'], ENT_QUOTES, 'UTF-8'); ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </section>
</main>
<?php if ($suppliers && $locations && $medications): ?>
<template id="purchase-line-template">
    <div class="purchase-line border rounded p-3 mb-3">
        <div class="row g-3 align-items-end">
            <div class="col-md-4"><label class="form-label">Product</label><select class="form-select" name="items[__INDEX__][medication_id]" required><option value="">Select product</option><?php foreach ($medications as $medication): ?><option value="<?php echo (int) $medication['id']; ?>"><?php echo htmlspecialchars($medication['name'] . ($medication['brand'] ? ' / ' . $medication['brand'] : ''), ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
            <div class="col-md-2"><label class="form-label">Batch</label><input class="form-control" name="items[__INDEX__][batch_number]" maxlength="50" required></div>
            <div class="col-md-2" style="min-width: 150px;"><label class="form-label">Expiry</label><input class="form-control" type="date" name="items[__INDEX__][expiry_date]" min="<?php echo date('Y-m-d'); ?>" required></div>
            <div class="col-md-1" style="min-width: 120px;"><label class="form-label">Qty</label><input class="form-control quantity-input" type="number" name="items[__INDEX__][quantity]" min="1" max="4294967295" step="1" inputmode="numeric" value="" autocomplete="off" required></div>
            <div class="col-md-2"><label class="form-label">Unit cost</label><input class="form-control" type="number" name="items[__INDEX__][unit_cost]" min="0" step="0.01" required></div>
            <div class="col-md-1"><button class="btn btn-outline-danger remove-line" type="button" aria-label="Remove line">×</button></div>
        </div>
    </div>
</template>
<script>
let purchaseLineIndex = 0;
const purchaseLines = document.getElementById('purchase-lines');
function addPurchaseLine() {
    const template = document.getElementById('purchase-line-template');
    const fragment = template.content.cloneNode(true);
    fragment.querySelectorAll('[name]').forEach((input) => {
        input.name = input.name.replace(/__INDEX__/g, String(purchaseLineIndex));
    });
    fragment.querySelectorAll('.quantity-input').forEach((input) => {
        input.removeAttribute('disabled');
        input.removeAttribute('readonly');
    });
    fragment.querySelector('.remove-line').addEventListener('click', (event) => {
        if (purchaseLines.children.length > 1) event.currentTarget.closest('.purchase-line').remove();
    });
    purchaseLines.appendChild(fragment);
    purchaseLineIndex += 1;
}
document.getElementById('add-line').addEventListener('click', addPurchaseLine);
addPurchaseLine();
</script>
<?php endif; ?>
</body>
</html>
