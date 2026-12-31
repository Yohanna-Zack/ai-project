<?php
require_once 'db_connect.php';

// Fetch medications that currently have available stock batches
$sql = "SELECT m.id AS medication_id, m.name, m.price, s.id AS stock_id, s.quantity, s.batch_number
        FROM medications m
        JOIN stocks s ON m.id = s.medication_id
        ORDER BY m.name ASC";
$items = $pdo->query($sql)->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Pharmacy POS Checkout</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light py-5">
<div class="container" style="max-width: 700px;">
    <div class="card shadow-sm border-0">
        <div class="card-header bg-primary text-white">
            <h4 class="mb-0">Point of Sale (POS) Checkout</h4>
        </div>
        <div class="card-body p-4">

            <?php if (isset($_GET['status']) && $_GET['status'] === 'success'): ?>
                <div class="alert alert-success">Transaction Completed! Stock updated atomically.</div>
            <?php elseif (isset($_GET['error'])): ?>
                <div class="alert alert-danger"><?php echo htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <form action="process_sale.php" method="POST">
                <div class="mb-3">
                    <label class="form-label font-weight-bold">Select Medication to Dispense</label>
                    <select name="stock_id" class="form-select" required>
                        <option value="">-- Choose item --</option>
                        <?php foreach ($items as $item): ?>
                            <option value="<?php echo $item['stock_id']; ?>">
                                <?php echo htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8'); ?> 
                                (Batch: <?php echo htmlspecialchars($item['batch_number'], ENT_QUOTES, 'UTF-8'); ?>) 
                                — $<?php echo number_format($item['price'], 2); ?> 
                                [Available: <?php echo $item['quantity']; ?>]
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label">Quantity to Sell</label>
                    <input type="number" name="quantity" class="form-control" min="1" value="1" required>
                </div>

                <button type="submit" class="btn btn-success w-100 py-2">Complete Sale (Atomic Checkout)</button>
            </form>
        </div>
    </div>
</div>
</body>
</html>

