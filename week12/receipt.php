<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('sales');
require_once __DIR__ . '/db_connect.php';

$saleId = filter_var($_GET['sale_id'] ?? null, FILTER_VALIDATE_INT);
$thermal = ($_GET['format'] ?? '') === 'thermal';
if ($saleId === false || $saleId <= 0) {
    header('Location: sales.php?error=' . urlencode('Invalid receipt request.'));
    exit();
}

$sale = $pdo->prepare('SELECT s.id, s.invoice_number, s.total_amount, s.payment_status, s.sale_date, s.customer_id, p.full_name AS customer_name, u.full_name AS cashier_name, l.name AS location_name FROM sales s LEFT JOIN patients p ON p.id = s.customer_id LEFT JOIN users u ON u.id = s.staff_id LEFT JOIN stock_locations l ON l.id = s.location_id WHERE s.id = :sale_id LIMIT 1');
$sale->execute([':sale_id' => $saleId]);
$sale = $sale->fetch();
if (!$sale) {
    header('Location: sales.php?error=' . urlencode('Receipt not found.'));
    exit();
}

$items = $pdo->prepare('SELECT si.quantity, si.unit_price, si.subtotal, si.tax_amount, si.discount_amount, s.batch_number, m.name, m.brand FROM sale_items si JOIN medications m ON m.id = si.medication_id LEFT JOIN stocks s ON s.id = si.stock_id WHERE si.sale_id = :sale_id');
$items->execute([':sale_id' => $saleId]);
$items = $items->fetchAll();

$payments = $pdo->prepare('SELECT payment_method, amount, payment_reference FROM payment_records WHERE sale_id = :sale_id ORDER BY id ASC');
$payments->execute([':sale_id' => $saleId]);
$payments = $payments->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt <?php echo htmlspecialchars((string) $sale['invoice_number'], ENT_QUOTES, 'UTF-8'); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f8f9fa; }
        .receipt-box { max-width: <?php echo $thermal ? '80mm' : '210mm'; ?>; margin: 32px auto; background: white; padding: <?php echo $thermal ? '4mm' : '18mm'; ?>; border: 1px solid #dfe3e8; }
        .receipt-table td, .receipt-table th { padding: 8px 0; }
        @page { size: <?php echo $thermal ? '80mm auto' : 'A4'; ?>; margin: <?php echo $thermal ? '3mm' : '12mm'; ?>; }
        @media print {
            .no-print { display: none !important; }
            body { background: white; }
            .receipt-box { width: 100%; max-width: none; margin: 0; padding: 0; border: 0; }
            .receipt-table { font-size: <?php echo $thermal ? '9pt' : '11pt'; ?>; }
        }
    </style>
    <link href="app.css" rel="stylesheet">
</head>
<body>
    <div class="receipt-box">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h3 class="mb-0">PharmacyPOS</h3>
                <small class="text-muted">Prescription and retail sales</small>
            </div>
            <div class="text-end">
                <strong>Invoice</strong><br>
                <span><?php echo htmlspecialchars($sale['invoice_number'], ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
        </div>

        <div class="row mb-4">
            <div class="col-md-6">
                <strong>Customer</strong><br>
                <?php echo htmlspecialchars($sale['customer_name'] ?? 'Walk-in customer', ENT_QUOTES, 'UTF-8'); ?>
            </div>
            <?php if (!empty($sale['location_name'])): ?><div class="mb-3"><strong>Location:</strong> <?php echo htmlspecialchars($sale['location_name'], ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
            <div class="col-md-6 text-md-end">
                <strong>Cashier</strong><br>
                <?php echo htmlspecialchars($sale['cashier_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8'); ?>
            </div>
        </div>

        <table class="table receipt-table mb-4">
            <thead>
                <tr>
                    <th>Item</th>
                    <th class="text-end">Qty</th>
                    <th class="text-end">Price</th>
                    <th class="text-end">Discount</th>
                    <th class="text-end">Tax</th>
                    <th class="text-end">Total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8'); ?><?php if (!empty($item['brand'])): ?> <small class="text-muted">(<?php echo htmlspecialchars($item['brand'], ENT_QUOTES, 'UTF-8'); ?>)</small><?php endif; ?><?php if (!empty($item['batch_number'])): ?><br><small class="text-muted">Batch: <?php echo htmlspecialchars($item['batch_number'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?></td>
                        <td class="text-end"><?php echo (int) $item['quantity']; ?></td>
                        <td class="text-end"><?php echo formatCurrency((float) $item['unit_price']); ?></td>
                        <td class="text-end"><?php echo formatCurrency((float) $item['discount_amount']); ?></td>
                        <td class="text-end"><?php echo formatCurrency((float) $item['tax_amount']); ?></td>
                        <td class="text-end"><?php echo formatCurrency((float) $item['subtotal'] - (float) $item['discount_amount'] + (float) $item['tax_amount']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="text-end mb-3">
            <div><strong>Grand Total:</strong> <?php echo formatCurrency((float) $sale['total_amount']); ?></div>
            <div><strong>Payment Status:</strong> <?php echo htmlspecialchars($sale['payment_status'], ENT_QUOTES, 'UTF-8'); ?></div>
        </div>

        <div class="mb-3">
            <strong>Payments</strong>
            <ul class="list-group list-group-flush">
                <?php foreach ($payments as $payment): ?>
                    <li class="list-group-item d-flex justify-content-between">
                        <span><?php echo htmlspecialchars($payment['payment_method'], ENT_QUOTES, 'UTF-8'); ?><br><small class="text-muted"><?php echo htmlspecialchars($payment['payment_reference'], ENT_QUOTES, 'UTF-8'); ?></small></span>
                        <span><?php echo formatCurrency((float) $payment['amount']); ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="text-center no-print mt-4">
            <button class="btn btn-primary" onclick="window.print()">Print Receipt</button>
            <a class="btn btn-outline-primary" href="receipt.php?sale_id=<?php echo (int) $sale['id']; ?>&amp;format=thermal">Print 80mm</a>
            <a class="btn btn-outline-primary" href="receipt.php?sale_id=<?php echo (int) $sale['id']; ?>&amp;format=a4">Print A4</a>
            <button class="btn btn-outline-dark" type="button" id="download-receipt">Download Receipt</button>
            <a href="sales.php" class="btn btn-outline-secondary">Back</a>
        </div>
    </div>

    <script>
        document.getElementById('download-receipt')?.addEventListener('click', function () {
            const content = document.querySelector('.receipt-box').outerHTML;
            const blob = new Blob([content], { type: 'text/html;charset=utf-8' });
            const link = document.createElement('a');
            const fileName = 'receipt-<?php echo htmlspecialchars($sale['invoice_number'], ENT_QUOTES, 'UTF-8'); ?>.html';
            link.href = URL.createObjectURL(blob);
            link.download = fileName;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(link.href);
        });
    </script>
</body>
</html>
