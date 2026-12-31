<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin']);
requirePermission('sales');
require_once __DIR__ . '/db_connect.php';

$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } else {
        $token = strtolower(trim((string) ($_POST['submission_token'] ?? '')));
        $saleId = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
        $refundMethod = strtolower(trim((string) ($_POST['refund_method'] ?? '')));
        $postedItems = $_POST['items'] ?? [];
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || !$saleId || $saleId < 1
            || !in_array($refundMethod, ['cash', 'card', 'bank_transfer', 'wallet'], true)
            || !is_array($postedItems)) {
            $error = 'Select a valid sale and refund method.';
        } else {
            $requested = [];
            foreach ($postedItems as $saleItemId => $item) {
                if (!is_array($item)) {
                    $error = 'Invalid return item.';
                    break;
                }
                $saleItemId = filter_var($saleItemId, FILTER_VALIDATE_INT);
                $quantity = filter_var($item['quantity'] ?? 0, FILTER_VALIDATE_INT);
                if ($quantity === false || $quantity < 0 || ($quantity > 0 && (!$saleItemId || $saleItemId < 1))) {
                    $error = 'Return quantities must be positive whole numbers.';
                    break;
                }
                if ($quantity > 0) {
                    $requested[$saleItemId] = [
                        'quantity' => $quantity,
                        'restock' => !empty($item['restock']),
                    ];
                }
            }
            if ($error === '' && !$requested) {
                $error = 'Enter a return quantity for at least one item.';
            }
        }

        if ($error === '') {
            try {
                $pdo->beginTransaction();
                $duplicate = $pdo->prepare('SELECT id FROM sale_returns WHERE submission_token = :token LIMIT 1');
                $duplicate->execute([':token' => $token]);
                if ($duplicate->fetchColumn()) {
                    $pdo->rollBack();
                    $message = 'This return was already recorded.';
                } else {
                    $saleStmt = $pdo->prepare('SELECT id, customer_id, invoice_number FROM sales WHERE id = :id FOR UPDATE');
                    $saleStmt->execute([':id' => $saleId]);
                    $sale = $saleStmt->fetch();
                    if (!$sale) {
                        throw new RuntimeException('The selected sale could not be found.');
                    }
                    $paidStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payment_records WHERE sale_id = :sale_id');
                    $paidStmt->execute([':sale_id' => $saleId]);
                    $paidCents = (int) round((float) $paidStmt->fetchColumn() * 100);
                    $refundedStmt = $pdo->prepare('SELECT COALESCE(SUM(refund_amount), 0) FROM sale_returns WHERE sale_id = :sale_id');
                    $refundedStmt->execute([':sale_id' => $saleId]);
                    $priorRefundCents = (int) round((float) $refundedStmt->fetchColumn() * 100);

                    $lineStmt = $pdo->prepare('SELECT si.id, si.quantity, si.stock_id, si.subtotal, si.discount_amount, si.tax_amount, s.expiry_date, s.location_id FROM sale_items si LEFT JOIN stocks s ON s.id = si.stock_id WHERE si.id = :item_id AND si.sale_id = :sale_id FOR UPDATE');
                    $returnedStmt = $pdo->prepare('SELECT COALESCE(SUM(ri.quantity), 0), COALESCE(SUM(ri.refund_amount), 0) FROM sale_return_items ri JOIN sale_returns r ON r.id = ri.sale_return_id WHERE ri.sale_item_id = :item_id');
                    $returnLines = [];
                    $refundCents = 0;
                    foreach ($requested as $saleItemId => $item) {
                        $lineStmt->execute([':item_id' => $saleItemId, ':sale_id' => $saleId]);
                        $line = $lineStmt->fetch();
                        if (!$line) {
                            throw new RuntimeException('A selected return item does not belong to this sale.');
                        }
                        $returnedStmt->execute([':item_id' => $saleItemId]);
                        [$oldQuantity, $oldRefund] = $returnedStmt->fetch(PDO::FETCH_NUM);
                        $oldQuantity = (int) $oldQuantity;
                        $oldRefundCents = (int) round((float) $oldRefund * 100);
                        $soldQuantity = (int) $line['quantity'];
                        if ($oldQuantity + $item['quantity'] > $soldQuantity) {
                            throw new RuntimeException('Return quantity exceeds the unreturned quantity for a sale item.');
                        }
                        if ($item['restock'] && (!$line['stock_id'] || !$line['location_id'] || $line['location_status'] !== 'active'
                            || !$line['expiry_date'] || $line['expiry_date'] < date('Y-m-d'))) {
                            throw new RuntimeException('An expired or historical batch cannot be restocked.');
                        }
                        if ($item['restock']) {
                            $locationStmt = $pdo->prepare('SELECT status FROM stock_locations WHERE id = :id FOR UPDATE');
                            $locationStmt->execute([':id' => (int) $line['location_id']]);
                            if ($locationStmt->fetchColumn() !== 'active') {
                                throw new RuntimeException('The stock location is inactive and cannot receive returned stock.');
                            }
                        }
                        $lineTotalCents = (int) round(((float) $line['subtotal'] - (float) $line['discount_amount'] + (float) $line['tax_amount']) * 100);
                        $newReturnedQuantity = $oldQuantity + $item['quantity'];
                        $lineRefundCents = (int) round($lineTotalCents * $newReturnedQuantity / $soldQuantity) - $oldRefundCents;
                        if ($lineRefundCents < 0) {
                            throw new RuntimeException('Return calculations produced an invalid refund amount.');
                        }
                        $refundCents += $lineRefundCents;
                        $returnLines[] = [
                            'sale_item_id' => (int) $saleItemId,
                            'stock_id' => $line['stock_id'] !== null ? (int) $line['stock_id'] : null,
                            'quantity' => $item['quantity'],
                            'refund_cents' => $lineRefundCents,
                            'restock' => $item['restock'],
                        ];
                    }
                    if ($refundCents <= 0 || $priorRefundCents + $refundCents > $paidCents) {
                        throw new RuntimeException('The refund exceeds the amount paid or is zero.');
                    }

                    $wallet = null;
                    if ($refundMethod === 'wallet') {
                        if (!$sale['customer_id']) {
                            throw new RuntimeException('Wallet refunds require a customer linked to the original sale.');
                        }
                        $walletStmt = $pdo->prepare('SELECT id, balance FROM customer_wallets WHERE patient_id = :patient_id AND status = "active" FOR UPDATE');
                        $walletStmt->execute([':patient_id' => (int) $sale['customer_id']]);
                        $wallet = $walletStmt->fetch();
                        if (!$wallet) {
                            throw new RuntimeException('The customer does not have an active wallet for this refund.');
                        }
                    }

                    $reference = 'RET-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));
                    $returnStmt = $pdo->prepare('INSERT INTO sale_returns (reference_number, submission_token, sale_id, refund_method, refund_amount, processed_by) VALUES (:reference, :token, :sale_id, :method, :amount, :user_id)');
                    $returnStmt->execute([
                        ':reference' => $reference,
                        ':token' => $token,
                        ':sale_id' => $saleId,
                        ':method' => $refundMethod,
                        ':amount' => $refundCents / 100,
                        ':user_id' => (int) $_SESSION['user_id'],
                    ]);
                    $returnId = (int) $pdo->lastInsertId();
                    $returnItemStmt = $pdo->prepare('INSERT INTO sale_return_items (sale_return_id, sale_item_id, stock_id, quantity, refund_amount, restocked) VALUES (:return_id, :sale_item_id, :stock_id, :quantity, :refund_amount, :restocked)');
                    $stockUpdate = $pdo->prepare('UPDATE stocks SET quantity = quantity + :quantity WHERE id = :stock_id');
                    $adjustmentInsert = $pdo->prepare('INSERT INTO stock_adjustments (stock_id, adjustment_quantity, reason, adjusted_by) VALUES (:stock_id, :quantity, :reason, :user_id)');
                    foreach ($returnLines as $line) {
                        if ($line['restock']) {
                            $stockUpdate->execute([':quantity' => $line['quantity'], ':stock_id' => $line['stock_id']]);
                            $adjustmentInsert->execute([
                                ':stock_id' => $line['stock_id'],
                                ':quantity' => $line['quantity'],
                                ':reason' => 'Customer return ' . $reference,
                                ':user_id' => (int) $_SESSION['user_id'],
                            ]);
                        }
                        $returnItemStmt->execute([
                            ':return_id' => $returnId,
                            ':sale_item_id' => $line['sale_item_id'],
                            ':stock_id' => $line['stock_id'],
                            ':quantity' => $line['quantity'],
                            ':refund_amount' => $line['refund_cents'] / 100,
                            ':restocked' => $line['restock'] ? 1 : 0,
                        ]);
                    }
                    if ($wallet) {
                        $newBalance = round((float) $wallet['balance'] + $refundCents / 100, 2);
                        $walletUpdate = $pdo->prepare('UPDATE customer_wallets SET balance = :balance WHERE id = :id');
                        $walletUpdate->execute([':balance' => $newBalance, ':id' => (int) $wallet['id']]);
                        $walletLedger = $pdo->prepare('INSERT INTO wallet_transactions (wallet_id, type, amount, reference_number, payment_method, performed_by, balance_after, notes, related_sale_id) VALUES (:wallet_id, "refund", :amount, :reference, "wallet", :user_id, :balance_after, :notes, :sale_id)');
                        $walletLedger->execute([
                            ':wallet_id' => (int) $wallet['id'],
                            ':amount' => $refundCents / 100,
                            ':reference' => $reference,
                            ':user_id' => (int) $_SESSION['user_id'],
                            ':balance_after' => $newBalance,
                            ':notes' => 'Refund for invoice ' . $sale['invoice_number'],
                            ':sale_id' => $saleId,
                        ]);
                    }
                    logActivity($pdo, (int) $_SESSION['user_id'], 'sale_returned', 'sale_return', $reference . ' refunded ' . number_format($refundCents / 100, 2), $returnId);
                    $pdo->commit();
                    $message = 'Return ' . $reference . ' recorded. Refund: ' . formatCurrency($refundCents / 100);
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Sale return failed: ' . $e->getMessage());
                    $error = 'The return could not be saved. No stock or payment changes were made.';
                } else {
                    $error = $e->getMessage();
                }
            }
        }
    }
}

$sales = $pdo->query('SELECT s.id, s.invoice_number, s.sale_date, s.total_amount, p.full_name FROM sales s LEFT JOIN patients p ON p.id = s.customer_id ORDER BY s.sale_date DESC LIMIT 300')->fetchAll();
$selectedSaleId = filter_var($_GET['sale_id'] ?? $_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
$sale = null;
$saleItems = [];
$returnToken = bin2hex(random_bytes(32));
if ($selectedSaleId && $selectedSaleId > 0) {
    $saleStmt = $pdo->prepare('SELECT s.id, s.invoice_number, s.sale_date, s.total_amount, p.full_name FROM sales s LEFT JOIN patients p ON p.id = s.customer_id WHERE s.id = :id');
    $saleStmt->execute([':id' => $selectedSaleId]);
    $sale = $saleStmt->fetch();
    if ($sale) {
        $itemsStmt = $pdo->prepare('SELECT si.id, si.quantity, si.unit_price, si.subtotal, si.discount_amount, si.tax_amount, m.name, s.expiry_date, s.batch_number, si.stock_id, l.status AS location_status, COALESCE(returned.returned_quantity, 0) AS returned_quantity, (s.id IS NOT NULL AND s.expiry_date >= CURDATE() AND l.status = "active") AS can_restock FROM sale_items si JOIN medications m ON m.id = si.medication_id LEFT JOIN stocks s ON s.id = si.stock_id LEFT JOIN stock_locations l ON l.id = s.location_id LEFT JOIN (SELECT ri.sale_item_id, SUM(ri.quantity) AS returned_quantity FROM sale_return_items ri JOIN sale_returns sr ON sr.id = ri.sale_return_id GROUP BY ri.sale_item_id) returned ON returned.sale_item_id = si.id WHERE si.sale_id = :sale_id ORDER BY m.name');
        $itemsStmt->execute([':sale_id' => $selectedSaleId]);
        $saleItems = $itemsStmt->fetchAll();
    }
}
$recentReturns = $pdo->query('SELECT r.reference_number, r.created_at, s.invoice_number, r.refund_method, r.refund_amount, u.full_name FROM sale_returns r JOIN sales s ON s.id = r.sale_id JOIN users u ON u.id = r.processed_by ORDER BY r.created_at DESC LIMIT 20')->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Returns</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4"><h1 class="h2 mb-0">Customer Returns</h1><a href="admin_dashboard.php" class="btn btn-outline-secondary">Dashboard</a></div>
    <?php if ($message !== ''): ?><div class="alert alert-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <section class="card shadow-sm mb-4">
        <div class="card-header"><strong>Record a return</strong></div>
        <div class="card-body">
            <form method="get" class="row g-3 align-items-end mb-4">
                <div class="col-md-9"><label class="form-label" for="sale_id">Original sale</label><select class="form-select" id="sale_id" name="sale_id" required><option value="">Select invoice</option><?php foreach ($sales as $item): ?><option value="<?php echo (int) $item['id']; ?>" <?php echo (int) $selectedSaleId === (int) $item['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($item['invoice_number'] . ' / ' . ($item['full_name'] ?? 'Walk-in') . ' / ' . $item['sale_date'] . ' / ' . formatCurrency((float) $item['total_amount']), ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><button class="btn btn-outline-primary w-100" type="submit">Load Sale</button></div>
            </form>
            <?php if ($sale): ?>
                <div class="mb-3"><strong>Invoice:</strong> <?php echo htmlspecialchars($sale['invoice_number'], ENT_QUOTES, 'UTF-8'); ?> <span class="text-muted">| <?php echo htmlspecialchars($sale['sale_date'], ENT_QUOTES, 'UTF-8'); ?></span></div>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="submission_token" value="<?php echo htmlspecialchars($returnToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="sale_id" value="<?php echo (int) $sale['id']; ?>">
                    <div class="table-responsive"><table class="table table-bordered align-middle"><thead><tr><th>Product / Batch</th><th>Sold</th><th>Previously returned</th><th>Return qty</th><th>Restock</th></tr></thead><tbody>
                    <?php foreach ($saleItems as $item): ?>
                        <?php $remaining = max(0, (int) $item['quantity'] - (int) $item['returned_quantity']); ?>
                        <tr>
                            <td><?php echo htmlspecialchars($item['name'] . ($item['batch_number'] ? ' / ' . $item['batch_number'] : ''), ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo (int) $item['quantity']; ?></td>
                            <td><?php echo (int) $item['returned_quantity']; ?></td>
                            <td><input class="form-control" type="number" name="items[<?php echo (int) $item['id']; ?>][quantity]" min="0" max="<?php echo $remaining; ?>" step="1" value="0" <?php echo $remaining === 0 ? 'disabled' : ''; ?>></td>
                            <td><?php if ((int) $item['can_restock'] === 1 && $remaining > 0): ?><input class="form-check-input" type="checkbox" name="items[<?php echo (int) $item['id']; ?>][restock]" value="1" aria-label="Restock returned <?php echo htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8'); ?>"><?php else: ?><span class="text-muted">Unavailable</span><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody></table></div>
                    <div class="row g-3 align-items-end">
                        <div class="col-md-6"><label class="form-label" for="refund_method">Refund method</label><select class="form-select" id="refund_method" name="refund_method" required><option value="cash">Cash</option><option value="card">Card</option><option value="bank_transfer">Bank transfer</option><option value="wallet">Customer wallet</option></select></div>
                        <div class="col-md-6"><button class="btn btn-warning w-100" type="submit">Record Return and Refund</button></div>
                    </div>
                </form>
            <?php elseif ($selectedSaleId): ?>
                <div class="text-muted">Sale not found.</div>
            <?php else: ?>
                <div class="text-muted">Choose an invoice to review eligible items.</div>
            <?php endif; ?>
        </div>
    </section>
    <section class="card shadow-sm">
        <div class="card-header"><strong>Recent Returns</strong></div>
        <div class="table-responsive"><table class="table table-striped mb-0"><thead><tr><th>Reference</th><th>Date</th><th>Invoice</th><th>Method</th><th>Refund</th><th>Processed by</th></tr></thead><tbody>
        <?php if (!$recentReturns): ?><tr><td colspan="6" class="text-center text-muted">No returns recorded.</td></tr><?php endif; ?>
        <?php foreach ($recentReturns as $return): ?><tr><td><?php echo htmlspecialchars($return['reference_number'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($return['created_at'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($return['invoice_number'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $return['refund_method'])), ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo formatCurrency((float) $return['refund_amount']); ?></td><td><?php echo htmlspecialchars($return['full_name'], ENT_QUOTES, 'UTF-8'); ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </section>
</main>
</body>
</html>
