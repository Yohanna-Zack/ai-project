<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('sales');
require_once __DIR__ . '/db_connect.php';

$locations = $pdo->query('SELECT id, name, is_default FROM stock_locations WHERE status = "active" ORDER BY is_default DESC, name')->fetchAll();
$defaultLocationId = 0;
foreach ($locations as $location) {
    if ((int) $location['is_default'] === 1) {
        $defaultLocationId = (int) $location['id'];
        break;
    }
}
$items = $pdo->query('SELECT m.id AS medication_id, m.name, m.brand, m.price, s.id AS stock_id, s.location_id, s.quantity, s.batch_number, l.name AS location_name FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id WHERE s.quantity > 0 AND s.expiry_date >= CURDATE() AND l.status = "active" ORDER BY m.name ASC, s.expiry_date ASC')->fetchAll();
$patients = $pdo->query('SELECT id, full_name FROM patients ORDER BY full_name ASC')->fetchAll();
$receiptSearch = trim((string) ($_GET['search'] ?? ''));
if ($receiptSearch === '') {
    $recentSales = $pdo->query('SELECT s.id, s.invoice_number, s.total_amount, s.payment_status, s.sale_date, p.full_name AS customer_name FROM sales s LEFT JOIN patients p ON p.id = s.customer_id ORDER BY s.sale_date DESC LIMIT 10')->fetchAll();
} else {
    $receiptStmt = $pdo->prepare('SELECT s.id, s.invoice_number, s.total_amount, s.payment_status, s.sale_date, p.full_name AS customer_name FROM sales s LEFT JOIN patients p ON p.id = s.customer_id WHERE s.invoice_number LIKE :invoice OR p.full_name LIKE :customer ORDER BY s.sale_date DESC LIMIT 50');
    $receiptStmt->execute([':invoice' => '%' . $receiptSearch . '%', ':customer' => '%' . $receiptSearch . '%']);
    $recentSales = $receiptStmt->fetchAll();
}
$submissionToken = bin2hex(random_bytes(32));
$canDiscount = ($_SESSION['role'] ?? '') === 'admin' || in_array('discounts', $_SESSION['permissions'] ?? [], true);
$canCreditSale = ($_SESSION['role'] ?? '') === 'admin' || in_array('credit_sales', $_SESSION['permissions'] ?? [], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sales Checkout</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        :root {
            --page-bg: #eef4ff;
            --page-bg-2: #f8fafc;
            --panel-bg: rgba(255, 255, 255, 0.96);
            --panel-border: rgba(148, 163, 184, 0.2);
            --soft-ink: #1e293b;
            --muted: #64748b;
            --primary: #1d4ed8;
            --primary-soft: #dbeafe;
            --secondary: #0f172a;
            --success: #16a34a;
            --warning: #d97706;
            --shadow: 0 18px 40px rgba(15, 23, 42, 0.12);
        }

        body {
            background:
                radial-gradient(circle at top left, rgba(96, 165, 250, 0.14), transparent 25%),
                radial-gradient(circle at top right, rgba(59, 130, 246, 0.10), transparent 30%),
                linear-gradient(180deg, var(--page-bg) 0%, var(--page-bg-2) 100%);
            color: var(--soft-ink);
            font-family: "Segoe UI", Inter, "Helvetica Neue", Arial, sans-serif;
            letter-spacing: -0.01em;
        }

        .page-shell {
            max-width: 1220px;
            padding-top: 2rem;
            padding-bottom: 2rem;
        }

        .panel {
            background: var(--panel-bg);
            border: 1px solid var(--panel-border);
            border-radius: 22px;
            box-shadow: var(--shadow);
            backdrop-filter: blur(4px);
        }

        .text-muted,
        .form-label,
        .summary-label {
            color: var(--muted) !important;
        }

        h2,
        h5 {
            color: var(--soft-ink);
            letter-spacing: -0.03em;
            font-weight: 700;
        }

        .btn {
            border-radius: 12px;
            padding: 0.7rem 1.1rem;
            font-weight: 600;
            transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
            box-shadow: none;
        }

        .btn:hover {
            transform: translateY(-1px);
        }

        .btn-primary,
        .btn-dark,
        .btn-success {
            border: none;
            box-shadow: 0 12px 24px rgba(29, 78, 216, 0.18);
        }

        .btn-outline-primary {
            color: var(--primary);
            border-color: rgba(29, 78, 216, 0.25);
            background: rgba(255, 255, 255, 0.62);
        }

        .btn-outline-secondary {
            border-color: rgba(148, 163, 184, 0.5);
            color: var(--secondary);
            background: rgba(255, 255, 255, 0.6);
        }

        .btn-outline-dark {
            border-color: rgba(15, 23, 42, 0.2);
            color: var(--secondary);
            background: rgba(255, 255, 255, 0.72);
        }

        .btn-outline-danger {
            border-color: rgba(220, 38, 38, 0.24);
            color: #b91c1c;
            background: rgba(254, 242, 242, 0.8);
        }

        .form-control,
        .form-select {
            background: rgba(255, 255, 255, 0.9);
            border: 1px solid rgba(148, 163, 184, 0.36);
            border-radius: 12px;
            color: var(--soft-ink);
            min-height: 46px;
            box-shadow: inset 0 1px 2px rgba(15, 23, 42, 0.025);
            transition: border-color 0.18s ease, box-shadow 0.18s ease, background 0.18s ease;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: rgba(29, 78, 216, 0.55);
            box-shadow: 0 0 0 0.22rem rgba(96, 165, 250, 0.18);
            background: #ffffff;
        }

        .form-label {
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            margin-bottom: 0.55rem;
        }

        .form-check-input {
            width: 2.8rem;
            height: 1.5rem;
            border-color: rgba(148, 163, 184, 0.75);
            background-color: #e2e8f0;
            cursor: pointer;
        }

        .form-check-input:checked {
            background-color: var(--primary);
            border-color: var(--primary);
            box-shadow: none;
        }

        .form-check-label {
            color: var(--soft-ink);
            font-weight: 600;
        }

        .item-row,
        .payment-row {
            background: linear-gradient(180deg, #ffffff 0%, #f8fbff 100%);
            border: 1px solid rgba(148, 163, 184, 0.22);
            border-left: 4px solid rgba(29, 78, 216, 0.5);
            border-radius: 16px;
            padding: 1rem 1.15rem;
            margin-bottom: 1rem;
            box-shadow: 0 10px 24px rgba(15, 23, 42, 0.04);
        }

        .summary-box {
            background: linear-gradient(180deg, rgba(248, 250, 252, 0.95) 0%, rgba(239, 246, 255, 0.95) 100%);
            border: 1px solid rgba(191, 219, 254, 0.8);
            border-radius: 18px;
            padding: 1.25rem 1rem;
            box-shadow: 0 14px 28px rgba(37, 99, 235, 0.08);
        }

        .summary-label {
            display: block;
            font-size: 0.74rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 0.35rem;
        }

        .summary-value {
            font-size: 1.02rem;
            font-weight: 700;
            color: var(--soft-ink);
        }

        #summary-grand-total,
        #summary-change {
            font-size: 1.2rem;
            font-weight: 800;
        }

        .form-control-plaintext {
            min-height: 46px;
            display: flex;
            align-items: center;
            padding: 0.375rem 0;
            border-radius: 12px;
            color: var(--soft-ink);
            font-weight: 700;
        }

        .alert {
            border: none;
            border-radius: 14px;
            padding: 0.9rem 1rem;
            font-weight: 600;
            box-shadow: 0 8px 18px rgba(15, 23, 42, 0.04);
        }

        .alert-success {
            background: rgba(220, 252, 231, 0.9);
            color: #166534;
        }

        .alert-danger {
            background: rgba(254, 226, 226, 0.9);
            color: #991b1b;
        }

        .btn-group .btn {
            border-radius: 12px;
            margin-right: 0.35rem;
        }

        @media (max-width: 767.98px) {
            .page-shell {
                padding-top: 1rem;
            }

            .panel {
                border-radius: 18px;
            }

            .btn-group {
                width: 100%;
            }

            .btn-group .btn {
                flex: 1 1 auto;
                margin-right: 0.25rem;
                margin-bottom: 0.25rem;
            }
        }
    </style>
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <div class="container py-4 page-shell">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
            <div>
                <p class="text-muted mb-1">Pharmacy Operations</p>
                <h2 class="mb-0">Sales Dashboard</h2>
            </div>
            <div class="btn-group">
                <?php if (($_SESSION['role'] ?? '') === 'admin' || in_array('reports', $_SESSION['permissions'] ?? [], true)): ?><a href="reports.php" class="btn btn-outline-primary">Reports</a><?php endif; ?>
                <?php if (($_SESSION['role'] ?? '') === 'admin' || in_array('wallets', $_SESSION['permissions'] ?? [], true)): ?><a href="wallets.php" class="btn btn-outline-secondary">Wallets</a><?php endif; ?>
                <a href="<?php echo ($_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'staff_dashboard.php'; ?>" class="btn btn-dark">Dashboard</a>
            </div>
        </div>

        <div class="panel p-3 mb-4">
            <?php if (isset($_GET['status']) && $_GET['status'] === 'success'): ?>
                <div class="alert alert-success mb-0">Transaction completed successfully.</div>
            <?php elseif (isset($_GET['error'])): ?>
                <div class="alert alert-danger mb-0"><?php echo htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <form id="sale-form" method="POST" action="process_sale.php" novalidate>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="submission_token" value="<?php echo htmlspecialchars($submissionToken, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="row g-3 mb-4">
                    <div class="col-md-4">
                        <label class="form-label" for="sale-location">Stock location</label>
                        <select id="sale-location" name="location_id" class="form-select" required>
                            <?php foreach ($locations as $location): ?>
                                <option value="<?php echo (int) $location['id']; ?>" <?php echo (int) $location['id'] === $defaultLocationId ? 'selected' : ''; ?>><?php echo htmlspecialchars($location['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label">Customer / Patient</label>
                        <select name="customer_id" class="form-select">
                            <option value="">Walk-in customer</option>
                            <?php foreach ($patients as $patient): ?>
                                <option value="<?php echo (int) $patient['id']; ?>"><?php echo htmlspecialchars($patient['full_name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Wallet</label>
                        <div class="form-check form-switch mt-2">
                            <input class="form-check-input" type="checkbox" id="use_wallet" name="use_wallet" value="1">
                            <label class="form-check-label" for="use_wallet">Use wallet</label>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Credit</label>
                        <div class="form-check form-switch mt-2">
                            <input class="form-check-input" type="checkbox" id="allow_credit_sale" name="allow_credit_sale" value="1" <?php echo $canCreditSale ? '' : 'disabled'; ?>>
                            <label class="form-check-label" for="allow_credit_sale">Allow underpayment</label>
                        </div>
                    </div>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label">Quick item search</label>
                        <input type="text" id="item-search" class="form-control" placeholder="Search by medicine or brand" />
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Discount (%)</label>
                        <input type="number" id="discount_percent" name="discount_percent" class="form-control" min="0" max="100" step="0.01" value="0" <?php echo $canDiscount ? '' : 'disabled'; ?> />
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Tax (%)</label>
                        <input type="number" id="tax_percent" name="tax_percent" class="form-control" min="0" max="100" step="0.01" value="0" />
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="mb-0">Items</h5>
                    <button type="button" id="add-item-button" class="btn btn-outline-primary btn-sm">Add item</button>
                </div>

                <div id="sale-items-container"></div>

                <div class="row g-4 mt-2">
                    <div class="col-lg-8">
                        <div class="panel p-3">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="mb-0">Payments</h5>
                                <button type="button" id="add-payment-button" class="btn btn-outline-secondary btn-sm">Add payment</button>
                            </div>
                            <div id="payment-rows"></div>
                        </div>
                    </div>
                    <div class="col-lg-4">
                        <div class="summary-box">
                            <h5 class="mb-3">Summary</h5>
                            <div class="row g-3">
                                <div class="col-6"><span class="summary-label">Items</span><div class="summary-value" id="summary-item-count">0</div></div>
                                <div class="col-6"><span class="summary-label">Qty</span><div class="summary-value" id="summary-total-quantity">0</div></div>
                                <div class="col-6"><span class="summary-label">Subtotal</span><div class="summary-value" id="summary-subtotal">$0.00</div></div>
                                <div class="col-6"><span class="summary-label">Discount</span><div class="summary-value" id="summary-discount">$0.00</div></div>
                                <div class="col-6"><span class="summary-label">Tax</span><div class="summary-value" id="summary-tax">$0.00</div></div>
                                <div class="col-6"><span class="summary-label">Grand total</span><div class="summary-value text-success" id="summary-grand-total">$0.00</div></div>
                                <div class="col-6"><span class="summary-label">Paid</span><div class="summary-value" id="summary-total-paid">$0.00</div></div>
                                <div class="col-6"><span class="summary-label">Outstanding</span><div class="summary-value text-warning" id="summary-outstanding">$0.00</div></div>
                                <div class="col-12"><span class="summary-label">Change due</span><div class="summary-value text-primary" id="summary-change">$0.00</div></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="d-flex flex-wrap gap-2 mt-4">
                    <button type="submit" class="btn btn-success">Complete Sale</button>
                    <a href="sales.php" class="btn btn-outline-secondary">Reset</a>
                    <a href="<?php echo ($_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'staff_dashboard.php'; ?>" class="btn btn-outline-dark">Dashboard</a>
                </div>
            </form>
        </div>
    </div>

    <script>
        const availableItems = <?php echo json_encode($items, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

        const formatCurrency = (value) => new Intl.NumberFormat('en-US', {
            style: 'currency',
            currency: 'USD'
        }).format(Number(value || 0));

        const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (character) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
        })[character]);

        function makeItemRow(index = 0, selectedStockId = '', quantity = 1) {
            const row = document.createElement('div');
            row.className = 'item-row';
            row.dataset.index = index;
            row.innerHTML = `
                <div class="row g-3 align-items-end">
                    <div class="col-md-6">
                        <label class="form-label">Medicine</label>
                        <select name="items[${index}][stock_id]" class="form-select item-select" required>
                            <option value="">Select medicine</option>
                            ${availableItems.map((item) => `
                                <option value="${item.stock_id}" data-price="${Number(item.price || 0)}" data-location="${item.location_id}" ${String(item.stock_id) === String(selectedStockId) ? 'selected' : ''}>
                                    ${escapeHtml(item.name)} ${item.brand ? `(${escapeHtml(item.brand)})` : ''} — ${formatCurrency(item.price)} | ${escapeHtml(item.location_name)} | Batch ${escapeHtml(item.batch_number)} | Stock: ${Number(item.quantity || 0)}
                                </option>
                            `).join('')}
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Qty</label>
                        <input type="number" name="items[${index}][quantity]" class="form-control item-qty" min="1" step="1" value="${quantity}" required />
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Unit price</label>
                        <div class="form-control-plaintext fw-semibold line-unit-price">$0.00</div>
                    </div>
                    <div class="col-md-1">
                        <label class="form-label">Total</label>
                        <div class="form-control-plaintext fw-semibold text-success line-total">$0.00</div>
                    </div>
                    <div class="col-md-1 d-flex justify-content-end">
                        <button type="button" class="btn btn-outline-danger btn-sm remove-item-button" aria-label="Remove item">×</button>
                    </div>
                </div>
            `;

            const select = row.querySelector('.item-select');
            const qtyInput = row.querySelector('.item-qty');
            const removeButton = row.querySelector('.remove-item-button');

            removeButton.addEventListener('click', () => {
                if (document.querySelectorAll('.item-row').length > 1) {
                    row.remove();
                    updateSummary();
                }
            });

            select.addEventListener('change', updateSummary);
            qtyInput.addEventListener('input', updateSummary);
            return row;
        }

        function addItemRow(selectedStockId = '', quantity = 1) {
            const container = document.getElementById('sale-items-container');
            const rowIndex = container.children.length;
            container.appendChild(makeItemRow(rowIndex, selectedStockId, quantity));
            updateSummary();
        }

        function makePaymentRow(index = 0, method = 'cash', amount = 0) {
            const row = document.createElement('div');
            row.className = 'payment-row';
            row.dataset.index = index;
            row.innerHTML = `
                <div class="row g-3 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label">Payment method</label>
                        <select name="payments[${index}][method]" class="form-select payment-method" required>
                            <option value="cash" ${method === 'cash' ? 'selected' : ''}>Cash</option>
                            <option value="card" ${method === 'card' ? 'selected' : ''}>POS / Card</option>
                            <option value="bank_transfer" ${method === 'bank_transfer' ? 'selected' : ''}>Bank Transfer</option>
                            <option value="wallet" ${method === 'wallet' ? 'selected' : ''}>Wallet</option>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label">Amount</label>
                        <input type="number" name="payments[${index}][amount]" class="form-control payment-amount" min="0" step="0.01" value="${Number(amount || 0).toFixed(2)}" required />
                    </div>
                    <div class="col-md-2 d-flex justify-content-end">
                        <button type="button" class="btn btn-outline-danger btn-sm remove-payment-button">Remove</button>
                    </div>
                </div>
            `;

            row.querySelector('.payment-amount').addEventListener('input', updateSummary);
            row.querySelector('.payment-method').addEventListener('change', (event) => {
                if (event.target.value === 'wallet') {
                    document.getElementById('use_wallet').checked = true;
                }
                updateSummary();
            });
            row.querySelector('.remove-payment-button').addEventListener('click', () => {
                if (document.querySelectorAll('.payment-row').length > 1) {
                    row.remove();
                    updateSummary();
                }
            });

            return row;
        }

        function addPaymentRow(method = 'cash', amount = 0) {
            const container = document.getElementById('payment-rows');
            const rowIndex = container.children.length;
            container.appendChild(makePaymentRow(rowIndex, method, amount));
            updateSummary();
        }

        function updateSummary() {
            const itemRows = document.querySelectorAll('.item-row');
            let itemCount = 0;
            let totalQty = 0;
            let subtotalCents = 0;
            const subtotalsByStock = new Map();

            itemRows.forEach((row) => {
                const select = row.querySelector('.item-select');
                const qtyInput = row.querySelector('.item-qty');
                const unitPrice = row.querySelector('.line-unit-price');
                const totalPrice = row.querySelector('.line-total');
                const qty = Math.max(0, Number(qtyInput.value || 0));
                const price = Number(select.selectedOptions[0]?.dataset.price || 0);
                const lineTotalCents = Math.round(price * 100) * qty;

                unitPrice.textContent = formatCurrency(price);
                totalPrice.textContent = formatCurrency(lineTotalCents / 100);

                if (select.value) {
                    itemCount += 1;
                    subtotalCents += lineTotalCents;
                    subtotalsByStock.set(select.value, (subtotalsByStock.get(select.value) || 0) + lineTotalCents);
                }

                totalQty += qty;
            });

            const discountRate = Math.max(0, Number(document.getElementById('discount_percent').value || 0));
            const taxRate = Math.max(0, Number(document.getElementById('tax_percent').value || 0));
            let discountCents = 0;
            let taxCents = 0;
            subtotalsByStock.forEach((stockSubtotalCents) => {
                const stockDiscountCents = Math.round(stockSubtotalCents * discountRate / 100);
                discountCents += stockDiscountCents;
                taxCents += Math.round((stockSubtotalCents - stockDiscountCents) * taxRate / 100);
            });
            const grandTotalCents = subtotalCents - discountCents + taxCents;

            document.getElementById('summary-item-count').textContent = String(itemCount);
            document.getElementById('summary-total-quantity').textContent = String(totalQty);
            document.getElementById('summary-subtotal').textContent = formatCurrency(subtotalCents / 100);
            document.getElementById('summary-discount').textContent = formatCurrency(discountCents / 100);
            document.getElementById('summary-tax').textContent = formatCurrency(taxCents / 100);
            document.getElementById('summary-grand-total').textContent = formatCurrency(grandTotalCents / 100);

            const paymentRows = document.querySelectorAll('.payment-row');
            let totalPaidCents = 0;
            paymentRows.forEach((row) => {
                const input = row.querySelector('.payment-amount');
                totalPaidCents += Math.max(0, Math.round(Number(input.value || 0) * 100));
            });

            const outstandingCents = Math.max(0, grandTotalCents - totalPaidCents);
            const changeCents = Math.max(0, totalPaidCents - grandTotalCents);

            document.getElementById('summary-total-paid').textContent = formatCurrency(totalPaidCents / 100);
            document.getElementById('summary-outstanding').textContent = formatCurrency(outstandingCents / 100);
            document.getElementById('summary-change').textContent = formatCurrency(changeCents / 100);
        }

        document.getElementById('item-search').addEventListener('input', function () {
            const term = this.value.trim().toLowerCase();
            document.querySelectorAll('.item-select').forEach((select) => {
                Array.from(select.options).forEach((option) => {
                    if (!option.value) {
                        option.style.display = '';
                        return;
                    }

                    const optionText = option.text.toLowerCase();
                    option.style.display = (term === '' || optionText.includes(term)) ? '' : 'none';
                });
            });
        });

        document.getElementById('discount_percent').addEventListener('input', updateSummary);
        document.getElementById('tax_percent').addEventListener('input', updateSummary);
        document.getElementById('sale-location').addEventListener('change', function () {
            document.querySelectorAll('.item-select').forEach((select) => {
                Array.from(select.options).forEach((option) => {
                    if (!option.value) return;
                    option.hidden = option.dataset.location !== this.value;
                    option.disabled = option.hidden;
                });
                if (select.selectedOptions.length && select.selectedOptions[0].hidden) select.value = '';
            });
            updateSummary();
        });
        document.getElementById('add-item-button').addEventListener('click', () => addItemRow());
        document.getElementById('add-payment-button').addEventListener('click', () => addPaymentRow('cash', 0));

        document.getElementById('sale-form').addEventListener('submit', function (event) {
            const rows = document.querySelectorAll('.item-row');
            let hasValidItem = false;
            let totalQty = 0;

            rows.forEach((row) => {
                const select = row.querySelector('.item-select');
                const qty = Number(row.querySelector('.item-qty').value || 0);
                if (select.value && qty > 0) {
                    hasValidItem = true;
                    totalQty += qty;
                }
            });

            if (!hasValidItem || totalQty <= 0) {
                event.preventDefault();
                alert('Please add at least one valid item with quantity greater than zero.');
                return;
            }

            let totalPaid = 0;
            document.querySelectorAll('.payment-amount').forEach((input) => {
                totalPaid += Number(input.value || 0);
            });

            const grandTotal = Number(document.getElementById('summary-grand-total').textContent.replace(/[^0-9.-]+/g, '')) || 0;
            const allowCredit = document.getElementById('allow_credit_sale').checked;
            const useWallet = document.getElementById('use_wallet').checked;
            const walletSelected = Array.from(document.querySelectorAll('.payment-method'))
                .some((method) => method.value === 'wallet');

            if (useWallet !== walletSelected) {
                event.preventDefault();
                alert('Select an appropriate Payment Method.');
                return;
            }

            if (totalPaid < grandTotal && !allowCredit && !walletSelected) {
                event.preventDefault();
                alert('Payment is insufficient. Either add more payment or enable credit sale.');
            }
        });

        document.addEventListener('DOMContentLoaded', () => {
            addItemRow();
            addPaymentRow('cash', 0);
            document.getElementById('sale-location').dispatchEvent(new Event('change'));
            updateSummary();
        });
    </script>
    <div class="container page-shell">
    <div class="panel p-3 mt-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <h5 class="mb-0"><?php echo $receiptSearch === '' ? 'Recent Transactions' : 'Receipt Search Results'; ?></h5>
            <form method="get" class="d-flex gap-2">
                <input class="form-control" type="search" name="search" value="<?php echo htmlspecialchars($receiptSearch, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Invoice or customer" aria-label="Search receipts">
                <button class="btn btn-outline-primary" type="submit">Search</button>
                <?php if ($receiptSearch !== ''): ?><a class="btn btn-outline-secondary" href="sales.php">Clear</a><?php endif; ?>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Invoice</th><th>Customer</th><th>Date</th><th>Status</th><th class="text-end">Total</th><th></th></tr></thead>
                <tbody>
                <?php if (!$recentSales): ?><tr><td colspan="6" class="text-center text-muted">No previous sales.</td></tr><?php endif; ?>
                <?php foreach ($recentSales as $sale): ?>
                    <tr>
                        <td><?php echo htmlspecialchars((string) $sale['invoice_number'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($sale['customer_name'] ?? 'Walk-in customer', ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $sale['sale_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $sale['payment_status'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td class="text-end"><?php echo formatCurrency((float) $sale['total_amount']); ?></td>
                        <td><a class="btn btn-sm btn-outline-primary" href="receipt.php?sale_id=<?php echo (int) $sale['id']; ?>">View / Reprint</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    </div>
</body>
</html>
