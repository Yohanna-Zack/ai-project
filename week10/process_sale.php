<?php
require_once 'db_connect.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: index.php");
    exit();
}

$stock_id = (int)($_POST['stock_id'] ?? 0);
$quantity = (int)($_POST['quantity'] ?? 0);

if ($stock_id <= 0 || $quantity <= 0) {
    header("Location: index.php?error=" . urlencode("Invalid item or quantity selected."));
    exit();
}

try {
    // 1. Begin the Transaction (Turns off auto-commit)
    $pdo->beginTransaction();

    // 2. Fetch the current stock and price with a row-level lock
    $query = "SELECT s.id, s.quantity, s.medication_id, m.price 
              FROM stocks s
              JOIN medications m ON s.medication_id = m.id
              WHERE s.id = :stock_id 
              FOR UPDATE";
    $stmt = $pdo->prepare($query);
    $stmt->execute([':stock_id' => $stock_id]);
    $inventory = $stmt->fetch();

    if (!$inventory) {
        throw new Exception("Inventory record not found.");
    }

    // 3. Check for sufficient quantity
    if ($inventory['quantity'] < $quantity) {
        throw new Exception("Insufficient stock! Available: " . $inventory['quantity'] . ", Requested: " . $quantity);
    }

    // 4. Calculate total amount precisely
    $unit_price = (float)$inventory['price'];
    $total_amount = $unit_price * $quantity;

    // 5. Deduct the inventory quantity
    $update_sql = "UPDATE stocks SET quantity = quantity - :sold_qty WHERE id = :stock_id";
    $update_stmt = $pdo->prepare($update_sql);
    $update_stmt->execute([
        ':sold_qty' => $quantity,
        ':stock_id' => $stock_id
    ]);

    // 6. Record the sale header
    $sale_sql = "INSERT INTO sales (total_amount) VALUES (:total)";
    $sale_stmt = $pdo->prepare($sale_sql);
    $sale_stmt->execute([':total' => $total_amount]);
    $sale_id = $pdo->lastInsertId();

    // 7. Record the individual item sold
    $item_sql = "INSERT INTO sale_items (sale_id, medication_id, quantity, unit_price) 
                 VALUES (:sale_id, :med_id, :qty, :price)";
    $item_stmt = $pdo->prepare($item_sql);
    $item_stmt->execute([
        ':sale_id' => $sale_id,
        ':med_id'  => $inventory['medication_id'],
        ':qty'     => $quantity,
        ':price'   => $unit_price
    ]);

    // 8. Commit: Write all changes to disk permanently
    $pdo->commit();

    header("Location: index.php?status=success");
    exit();

} catch (Exception $e) {
    // If ANY step threw an exception, cancel all database modifications
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    header("Location: index.php?error=" . urlencode($e->getMessage()));
    exit();
}

