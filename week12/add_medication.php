<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('inventory');
require_once __DIR__ . '/db_connect.php';

$categories = $pdo->query('SELECT id, name FROM categories ORDER BY name ASC')->fetchAll();
$locations = $pdo->query('SELECT id, name, is_default FROM stock_locations WHERE status = "active" ORDER BY is_default DESC, name')->fetchAll();
$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } elseif (($_POST['action'] ?? '') === 'create_category') {
        if (($_SESSION['role'] ?? '') !== 'admin') {
            http_response_code(403);
            exit('Only an administrator can add categories.');
        }
        $categoryName = trim((string) ($_POST['category_name'] ?? ''));
        if ($categoryName === '' || strlen($categoryName) > 100) {
            $error = 'Enter a valid category name.';
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO categories (name) VALUES (:name)');
                $stmt->execute([':name' => $categoryName]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'category_created', 'category', $categoryName, (int) $pdo->lastInsertId());
                $message = 'Category added.';
                $categories = $pdo->query('SELECT id, name FROM categories ORDER BY name ASC')->fetchAll();
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $error = 'A category with that name already exists.';
                } else {
                    error_log('Category creation failed: ' . $e->getMessage());
                    $error = 'The category could not be added.';
                }
            }
        }
    } else {
    $name = trim($_POST['name'] ?? '');
    $brand = trim($_POST['brand'] ?? '');
    $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
    $priceInput = trim((string) ($_POST['price'] ?? ''));
    $price = is_numeric($priceInput) ? (float) $priceInput : 0;
    $unitCostInput = trim((string) ($_POST['unit_cost'] ?? '0'));
    $unitCost = is_numeric($unitCostInput) ? (float) $unitCostInput : 0;
    $locationId = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT);
    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
    $batchNumber = trim((string) ($_POST['batch_number'] ?? ''));
    $expiryDate = trim((string) ($_POST['expiry_date'] ?? ''));
    $minStockLevel = filter_var($_POST['min_stock_level'] ?? 10, FILTER_VALIDATE_INT);
    $shelfLifeDays = filter_var($_POST['shelf_life_days'] ?? 180, FILTER_VALIDATE_INT);

    $locationStmt = $pdo->prepare('SELECT COUNT(*) FROM stock_locations WHERE id = :id AND status = "active"');
    $locationStmt->execute([':id' => $locationId === false ? 0 : $locationId]);
    if ($error === '' && ($name === '' || strlen($name) > 150 || strlen($brand) > 100 || strlen($batchNumber) > 50
        || $categoryId === false || $categoryId <= 0 || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $priceInput) || !is_finite($price) || $price <= 0 || $price > 99999999.99
        || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $unitCostInput) || !is_finite($unitCost) || $unitCost < 0 || $unitCost > 99999999.99
        || $locationId === false || $locationId < 1 || (int) $locationStmt->fetchColumn() !== 1
        || $quantity === false || $quantity <= 0 || $quantity > 4294967295
        || $minStockLevel === false || $minStockLevel < 0 || $minStockLevel > 4294967295
        || $shelfLifeDays === false || $shelfLifeDays < 1 || $shelfLifeDays > 4294967295
        || ($expiryDate !== '' && !validMedicationDate($expiryDate)))) {
        $error = 'Please provide a valid medicine name, category, price, and quantity.';
    }

    if ($error === '') {
        if ($batchNumber === '') {
            $batchNumber = 'B-' . strtoupper(substr(str_replace(' ', '', $name), 0, 3)) . '-' . date('ymdHis');
        }

        if ($expiryDate === '') {
            $expiryDate = date('Y-m-d', strtotime('+' . $shelfLifeDays . ' days'));
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO medications (category_id, name, brand, price, min_stock_level, shelf_life_days) VALUES (:category_id, :name, :brand, :price, :min_stock_level, :shelf_life_days)');
            $stmt->execute([
                ':category_id' => $categoryId,
                ':name' => $name,
                ':brand' => $brand !== '' ? $brand : null,
                ':price' => round($price, 2),
                ':min_stock_level' => $minStockLevel,
                ':shelf_life_days' => $shelfLifeDays,
            ]);
            $medicationId = (int) $pdo->lastInsertId();
            $stockStmt = $pdo->prepare('INSERT INTO stocks (medication_id, location_id, batch_number, quantity, unit_cost, expiry_date, manufactured_date, shelf_life_days) VALUES (:medication_id, :location_id, :batch_number, :quantity, :unit_cost, :expiry_date, :manufactured_date, :shelf_life_days)');
            $stockStmt->execute([
                ':medication_id' => $medicationId,
                ':location_id' => $locationId,
                ':batch_number' => $batchNumber,
                ':quantity' => $quantity,
                ':unit_cost' => round($unitCost, 2),
                ':expiry_date' => $expiryDate,
                ':manufactured_date' => date('Y-m-d'),
                ':shelf_life_days' => $shelfLifeDays,
            ]);
            $stockId = (int) $pdo->lastInsertId();
            $movementStmt = $pdo->prepare('INSERT INTO stock_adjustments (stock_id, adjustment_quantity, reason, adjusted_by) VALUES (:stock_id, :quantity, :reason, :user_id)');
            $movementStmt->execute([
                ':stock_id' => $stockId,
                ':quantity' => $quantity,
                ':reason' => 'Opening stock entry',
                ':user_id' => (int) $_SESSION['user_id'],
            ]);
            logActivity($pdo, (int) $_SESSION['user_id'], 'stock_created', 'medication', 'Created medication and opening batch ' . $batchNumber, $medicationId);
            $pdo->commit();
            header('Location: medications.php?status=created');
            exit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && $e->getCode() === '23000') {
                $error = 'The category or batch number is already in use.';
            } elseif ($e instanceof PDOException) {
                error_log('Medication creation failed: ' . $e->getMessage());
                $error = 'The medication could not be saved. No changes were made.';
            } else {
                $error = $e->getMessage();
            }
        }
    }
    }
}

function validMedicationDate(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Medication</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <div class="container py-5" style="max-width: 620px;">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h4 class="mb-0">Add New Medication</h4>
            </div>
            <div class="card-body">
                <?php if (!empty($error)): ?>
                    <div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <?php if (!empty($message)): ?>
                    <div class="alert alert-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
                    <div class="border rounded p-3 mb-3">
                        <form method="POST" action="add_medication.php" class="row g-2 align-items-end">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="create_category">
                            <div class="col-md-8">
                                <label class="form-label" for="category_name">Add Category</label>
                                <input type="text" id="category_name" name="category_name" class="form-control" maxlength="100" required>
                            </div>
                            <div class="col-md-4 d-grid">
                                <button type="submit" class="btn btn-outline-primary">Add Category</button>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>

                <form method="POST" action="add_medication.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="mb-3">
                        <label class="form-label">Medication Name</label>
                        <input type="text" name="name" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Brand</label>
                        <input type="text" name="brand" class="form-control" maxlength="100" placeholder="Optional">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Category</label>
                        <select name="category_id" class="form-select" required>
                            <option value="">Select category</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?php echo (int) $category['id']; ?>"><?php echo htmlspecialchars($category['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="location_id">Stock Location</label>
                        <select id="location_id" name="location_id" class="form-select" required>
                            <option value="">Select location</option>
                            <?php foreach ($locations as $location): ?>
                                <option value="<?php echo (int) $location['id']; ?>" <?php echo (int) $location['is_default'] === 1 ? 'selected' : ''; ?>><?php echo htmlspecialchars($location['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Price ($)</label>
                        <input type="number" name="price" step="0.01" min="0.01" max="99999999.99" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="unit_cost">Unit Acquisition Cost ($)</label>
                        <input type="number" name="unit_cost" id="unit_cost" step="0.01" min="0" max="99999999.99" value="0.00" class="form-control" required>
                        <div class="form-text">Enter 0 only when the historical batch cost is unknown.</div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Quantity</label>
                            <input type="number" name="quantity" min="1" max="4294967295" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Minimum Stock Level</label>
                            <input type="number" name="min_stock_level" min="0" max="4294967295" value="10" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Batch Number</label>
                            <input type="text" name="batch_number" maxlength="50" class="form-control" placeholder="Optional - auto generated">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Shelf Life (days)</label>
                            <input type="number" name="shelf_life_days" min="1" max="4294967295" value="180" class="form-control">
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">Expiry Date</label>
                            <input type="date" name="expiry_date" class="form-control">
                        </div>
                    </div>
                    <div class="d-flex gap-2 mt-4">
                        <button type="submit" class="btn btn-success">Save Medication</button>
                        <a href="medications.php" class="btn btn-outline-secondary">Back to Inventory</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</body>
</html>
