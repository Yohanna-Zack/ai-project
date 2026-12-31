<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('sales');
require_once __DIR__ . '/db_connect.php';

function redirectSaleError(string $message): void
{
    header('Location: sales.php?error=' . urlencode($message));
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: sales.php');
    exit();
}
if (!verifyCsrfToken()) {
    redirectSaleError('Your session expired. Please reload checkout and try again.');
}

$submissionToken = strtolower(trim((string) ($_POST['submission_token'] ?? '')));
if (!preg_match('/^[a-f0-9]{64}$/', $submissionToken)) {
    redirectSaleError('Invalid checkout request. Please reload the sales page.');
}

$itemsInput = $_POST['items'] ?? [];
$locationId = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT);
if ($locationId === false || $locationId < 1) {
    redirectSaleError('Select a valid stock location.');
}
if (!is_array($itemsInput) || !$itemsInput) {
    redirectSaleError('Select at least one product.');
}
$quantities = [];
foreach ($itemsInput as $row) {
    if (!is_array($row)) {
        redirectSaleError('Invalid product selection.');
    }
    $stockId = filter_var($row['stock_id'] ?? null, FILTER_VALIDATE_INT);
    $quantity = filter_var($row['quantity'] ?? null, FILTER_VALIDATE_INT);
    if (!$stockId || !$quantity || $stockId < 1 || $quantity < 1) {
        redirectSaleError('Each selected product must have a valid stock batch and quantity.');
    }
    $quantities[$stockId] = ($quantities[$stockId] ?? 0) + $quantity;
}
ksort($quantities, SORT_NUMERIC);

$customerRaw = trim((string) ($_POST['customer_id'] ?? ''));
$customerId = null;
if ($customerRaw !== '') {
    $customerId = filter_var($customerRaw, FILTER_VALIDATE_INT);
    if (!$customerId || $customerId < 1) {
        redirectSaleError('Select a valid customer.');
    }
}
$discountRaw = $_POST['discount_percent'] ?? '0';
$taxRaw = $_POST['tax_percent'] ?? '0';
if (!is_numeric($discountRaw) || !is_numeric($taxRaw)
    || !is_finite((float) $discountRaw) || !is_finite((float) $taxRaw)
    || (float) $discountRaw < 0 || (float) $discountRaw > 100
    || (float) $taxRaw < 0 || (float) $taxRaw > 100) {
    redirectSaleError('Discount and tax must be between 0 and 100 percent.');
}
$discountPercent = (float) $discountRaw;
$taxPercent = (float) $taxRaw;
if ($discountPercent > 0 && ($_SESSION['role'] ?? '') !== 'admin'
    && !in_array('discounts', $_SESSION['permissions'] ?? [], true)) {
    redirectSaleError('Your account is not authorised to apply discounts.');
}
$allowCreditSale = !empty($_POST['allow_credit_sale']);
if ($allowCreditSale && ($_SESSION['role'] ?? '') !== 'admin'
    && !in_array('credit_sales', $_SESSION['permissions'] ?? [], true)) {
    redirectSaleError('Your account is not authorised to allow credit sales.');
}
$useWallet = !empty($_POST['use_wallet']);

$paymentEntries = [];
$walletSelected = false;
foreach ((array) ($_POST['payments'] ?? []) as $payment) {
    if (!is_array($payment)) {
        redirectSaleError('Invalid payment details.');
    }
    $method = strtolower(trim((string) ($payment['method'] ?? '')));
    $amountRaw = $payment['amount'] ?? null;
    $amountInput = is_scalar($amountRaw) ? trim((string) $amountRaw) : '';
    if (!in_array($method, ['cash', 'card', 'bank_transfer', 'wallet'], true)
        || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $amountInput)
        || !is_numeric($amountInput) || !is_finite((float) $amountInput) || (float) $amountInput > 99999999.99) {
        redirectSaleError('Enter a valid payment method and amount.');
    }
    $walletSelected = $walletSelected || $method === 'wallet';
    $amountCents = (int) round((float) $amountInput * 100);
    if ($amountCents > 0) {
        $paymentEntries[] = ['method' => $method, 'amount_cents' => $amountCents];
    }
}
if ($useWallet !== $walletSelected) {
    redirectSaleError('Select an appropriate Payment Method.');
}
if ($customerId === null && ($useWallet || $walletSelected)) {
    redirectSaleError('A customer must be selected for wallet payments.');
}

try {
    $pdo->beginTransaction();

    $duplicateStmt = $pdo->prepare('SELECT id FROM sales WHERE submission_token = :token LIMIT 1');
    $duplicateStmt->execute([':token' => $submissionToken]);
    $duplicateSaleId = $duplicateStmt->fetchColumn();
    if ($duplicateSaleId) {
        $pdo->commit();
        header('Location: receipt.php?sale_id=' . (int) $duplicateSaleId);
        exit();
    }

    $locationStmt = $pdo->prepare('SELECT id FROM stock_locations WHERE id = :location_id AND status = "active" FOR UPDATE');
    $locationStmt->execute([':location_id' => $locationId]);
    if (!$locationStmt->fetchColumn()) {
        throw new RuntimeException('The selected stock location is no longer active. Reload checkout.');
    }

    $lineItems = [];
    $subtotalCents = 0;
    $discountCents = 0;
    $taxCents = 0;
    $maxSaleAmountCents = 9999999999;
    $stockSelect = $pdo->prepare('SELECT s.id, s.location_id, s.quantity, s.unit_cost, s.medication_id, s.expiry_date, m.name, m.price FROM stocks s JOIN medications m ON m.id = s.medication_id WHERE s.id = :stock_id FOR UPDATE');
    foreach ($quantities as $stockId => $quantity) {
        $stockSelect->execute([':stock_id' => $stockId]);
        $inventory = $stockSelect->fetch();
        if (!$inventory) {
            throw new RuntimeException('An inventory batch was not found. Please refresh checkout.');
        }
        if ((int) $inventory['location_id'] !== $locationId) {
            throw new RuntimeException('All checkout items must come from the selected stock location.');
        }
        if ($inventory['expiry_date'] < date('Y-m-d')) {
            throw new RuntimeException($inventory['name'] . ' is expired and cannot be sold.');
        }
        if ((int) $inventory['quantity'] < $quantity) {
            throw new RuntimeException('Insufficient stock for ' . $inventory['name'] . '. Available: ' . (int) $inventory['quantity']);
        }

        $unitPriceCents = (int) round((float) $inventory['price'] * 100);
        if ($unitPriceCents > 0 && $quantity > intdiv($maxSaleAmountCents, $unitPriceCents)) {
            throw new RuntimeException('The sale total exceeds the supported amount.');
        }
        $lineSubtotalCents = $unitPriceCents * $quantity;
        $lineDiscountCents = (int) round($lineSubtotalCents * $discountPercent / 100);
        $lineTaxCents = (int) round(($lineSubtotalCents - $lineDiscountCents) * $taxPercent / 100);
        $subtotalCents += $lineSubtotalCents;
        $discountCents += $lineDiscountCents;
        $taxCents += $lineTaxCents;
        $lineItems[] = [
            'stock_id' => (int) $stockId,
            'medication_id' => (int) $inventory['medication_id'],
            'name' => $inventory['name'],
            'quantity' => $quantity,
            'unit_price' => $unitPriceCents / 100,
            'unit_cost' => round((float) $inventory['unit_cost'], 2),
            'subtotal' => $lineSubtotalCents / 100,
            'discount' => $lineDiscountCents / 100,
            'tax' => $lineTaxCents / 100,
        ];
    }
    $grandTotalCents = $subtotalCents - $discountCents + $taxCents;
    if ($grandTotalCents > $maxSaleAmountCents) {
        throw new RuntimeException('The sale total exceeds the supported amount.');
    }

    $wallet = null;
    $walletPaymentCents = 0;
    foreach ($paymentEntries as $payment) {
        if ($payment['method'] === 'wallet') {
            $walletPaymentCents += $payment['amount_cents'];
        }
    }
    if ($customerId !== null && ($useWallet || $walletSelected || $walletPaymentCents > 0)) {
        $walletStmt = $pdo->prepare('SELECT id, balance FROM customer_wallets WHERE patient_id = :patient_id AND status = "active" LIMIT 1 FOR UPDATE');
        $walletStmt->execute([':patient_id' => $customerId]);
        $wallet = $walletStmt->fetch();
        if (!$wallet) {
            throw new RuntimeException('No active wallet exists for the selected customer.');
        }
        if (($useWallet || $walletSelected) && $walletPaymentCents === 0) {
            $nonWalletTotal = array_sum(array_map(function ($payment) {
                return $payment['method'] === 'wallet' ? 0 : $payment['amount_cents'];
            }, $paymentEntries));
            $walletPaymentCents = min((int) round((float) $wallet['balance'] * 100), max(0, $grandTotalCents - $nonWalletTotal));
            if ($walletPaymentCents > 0) {
                $paymentEntries[] = ['method' => 'wallet', 'amount_cents' => $walletPaymentCents];
            }
        }
        if ($walletPaymentCents > (int) round((float) $wallet['balance'] * 100)) {
            throw new RuntimeException('Wallet payment exceeds the available wallet balance.');
        }
    }

    $totalPaymentCents = array_sum(array_column($paymentEntries, 'amount_cents'));
    if ($totalPaymentCents > $grandTotalCents) {
        throw new RuntimeException('Payments exceed the sale total. Adjust the payment amounts before checkout.');
    }
    if ($totalPaymentCents < $grandTotalCents && !$allowCreditSale) {
        throw new RuntimeException('Payment is insufficient. Add payment or enable an authorised credit sale.');
    }
    $paymentStatus = $totalPaymentCents >= $grandTotalCents
        ? 'paid'
        : ($totalPaymentCents > 0 ? 'partially_paid' : 'unpaid');
    $invoiceNumber = 'INV-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));

    $saleInsert = $pdo->prepare('INSERT INTO sales (invoice_number, submission_token, total_amount, customer_id, payment_status, staff_id, location_id) VALUES (:invoice_number, :submission_token, :total_amount, :customer_id, :payment_status, :staff_id, :location_id)');
    $saleInsert->execute([
        ':invoice_number' => $invoiceNumber,
        ':submission_token' => $submissionToken,
        ':total_amount' => $grandTotalCents / 100,
        ':customer_id' => $customerId,
        ':payment_status' => $paymentStatus,
        ':staff_id' => (int) $_SESSION['user_id'],
        ':location_id' => $locationId,
    ]);
    $saleId = (int) $pdo->lastInsertId();

    $stockUpdate = $pdo->prepare('UPDATE stocks SET quantity = quantity - :quantity WHERE id = :stock_id AND quantity >= :quantity_check AND expiry_date >= CURDATE()');
    $itemInsert = $pdo->prepare('INSERT INTO sale_items (sale_id, medication_id, stock_id, quantity, unit_price, unit_cost, subtotal, tax_amount, discount_amount) VALUES (:sale_id, :medication_id, :stock_id, :quantity, :unit_price, :unit_cost, :subtotal, :tax_amount, :discount_amount)');
    foreach ($lineItems as $item) {
        $stockUpdate->execute([':quantity' => $item['quantity'], ':stock_id' => $item['stock_id'], ':quantity_check' => $item['quantity']]);
        if ($stockUpdate->rowCount() !== 1) {
            throw new RuntimeException('Stock availability changed during checkout. Please try again.');
        }
        $itemInsert->execute([
            ':sale_id' => $saleId,
            ':medication_id' => $item['medication_id'],
            ':stock_id' => $item['stock_id'],
            ':quantity' => $item['quantity'],
            ':unit_price' => $item['unit_price'],
            ':unit_cost' => $item['unit_cost'],
            ':subtotal' => $item['subtotal'],
            ':tax_amount' => $item['tax'],
            ':discount_amount' => $item['discount'],
        ]);
    }

    if ($walletPaymentCents > 0 && $wallet) {
        $walletUpdate = $pdo->prepare('UPDATE customer_wallets SET balance = balance - :amount WHERE id = :wallet_id AND balance >= :minimum_balance');
        $walletUpdate->execute([
            ':amount' => $walletPaymentCents / 100,
            ':wallet_id' => (int) $wallet['id'],
            ':minimum_balance' => $walletPaymentCents / 100,
        ]);
        if ($walletUpdate->rowCount() !== 1) {
            throw new RuntimeException('Wallet balance changed during checkout. Please try again.');
        }
        $walletLedger = $pdo->prepare('INSERT INTO wallet_transactions (wallet_id, type, amount, reference_number, payment_method, performed_by, balance_after, notes, related_sale_id) VALUES (:wallet_id, "payment", :amount, :reference, "wallet", :user_id, :balance_after, :notes, :sale_id)');
        $walletLedger->execute([
            ':wallet_id' => (int) $wallet['id'],
            ':amount' => $walletPaymentCents / 100,
            ':reference' => 'WAL-' . strtoupper(bin2hex(random_bytes(12))),
            ':user_id' => (int) $_SESSION['user_id'],
            ':balance_after' => round((float) $wallet['balance'] - $walletPaymentCents / 100, 2),
            ':notes' => 'Payment for invoice ' . $invoiceNumber,
            ':sale_id' => $saleId,
        ]);
    }

    $paymentInsert = $pdo->prepare('INSERT INTO payment_records (sale_id, payment_method, amount, payment_reference, status) VALUES (:sale_id, :method, :amount, :reference, "paid")');
    foreach ($paymentEntries as $payment) {
        $paymentInsert->execute([
            ':sale_id' => $saleId,
            ':method' => $payment['method'],
            ':amount' => $payment['amount_cents'] / 100,
            ':reference' => strtoupper(substr($payment['method'], 0, 3)) . '-' . strtoupper(bin2hex(random_bytes(12))),
        ]);
    }

    logActivity($pdo, (int) $_SESSION['user_id'], 'sale_created', 'sale', 'Completed sale with invoice ' . $invoiceNumber, $saleId);
    $pdo->commit();
    header('Location: receipt.php?sale_id=' . $saleId);
    exit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($e instanceof PDOException) {
        $duplicateStmt = $pdo->prepare('SELECT id FROM sales WHERE submission_token = :token LIMIT 1');
        $duplicateStmt->execute([':token' => $submissionToken]);
        $existingSaleId = $duplicateStmt->fetchColumn();
        if ($existingSaleId) {
            header('Location: receipt.php?sale_id=' . (int) $existingSaleId);
            exit();
        }
        error_log('Sale processing failed: ' . $e->getMessage());
        redirectSaleError('The sale could not be completed due to a system error. No changes were saved.');
    }
    redirectSaleError($e->getMessage());
}
