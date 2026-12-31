<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('wallets');
require_once __DIR__ . '/db_connect.php';

$message = '';
$error = '';
$canAdjustWallet = ($_SESSION['role'] ?? '') === 'admin' || in_array('wallet_adjustments', $_SESSION['permissions'] ?? [], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } elseif (($_POST['action'] ?? '') === 'create_wallet') {
        $patientId = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$patientId || $patientId < 1) {
            $error = 'Select a valid customer.';
        } else {
            try {
                $walletNumber = 'WAL-' . strtoupper(bin2hex(random_bytes(6)));
                $stmt = $pdo->prepare('INSERT INTO customer_wallets (patient_id, wallet_number, balance, status) VALUES (:patient_id, :wallet_number, 0.00, "active")');
                $stmt->execute([':patient_id' => $patientId, ':wallet_number' => $walletNumber]);
                $walletId = (int) $pdo->lastInsertId();
                logActivity($pdo, (int) $_SESSION['user_id'], 'wallet_created', 'wallet', 'Created wallet ' . $walletNumber, $walletId);
                $message = 'Wallet created successfully.';
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $error = 'This customer already has a wallet.';
                } else {
                    throw $e;
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'wallet_transaction') {
        $walletId = filter_var($_POST['wallet_id'] ?? null, FILTER_VALIDATE_INT);
        $amountInput = trim((string) ($_POST['amount'] ?? ''));
        $type = (string) ($_POST['type'] ?? '');
        $method = (string) ($_POST['payment_method'] ?? '');
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $validTypes = ['deposit', 'withdrawal', 'refund', 'adjustment'];
        $amountValid = preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $amountInput) === 1;
        if (!$walletId || $walletId < 1 || !$amountValid || (float) $amountInput <= 0 || !in_array($type, $validTypes, true)) {
            $error = 'Select a customer wallet, transaction method, and positive amount with up to two decimal places.';
        } elseif ($type !== 'deposit' && ($_SESSION['role'] ?? '') !== 'admin'
            && !in_array('wallet_adjustments', $_SESSION['permissions'] ?? [], true)) {
            http_response_code(403);
            exit('Your account is not authorised to withdraw, refund, or adjust customer funds.');
        } elseif ($type === 'deposit' && !in_array($method, ['cash', 'card', 'bank_transfer'], true)) {
            $error = 'Select a valid funding method for the deposit.';
        } else {
            try {
                $amount = round((float) $amountInput, 2);
                $pdo->beginTransaction();
                $walletStmt = $pdo->prepare('SELECT id, wallet_number, balance, status FROM customer_wallets WHERE id = :id FOR UPDATE');
                $walletStmt->execute([':id' => $walletId]);
                $wallet = $walletStmt->fetch();
                if (!$wallet || $wallet['status'] !== 'active') {
                    throw new RuntimeException('An active wallet was not found.');
                }
                $delta = $type === 'withdrawal' ? -$amount : $amount;
                $newBalance = round((float) $wallet['balance'] + $delta, 2);
                if ($newBalance < 0) {
                    throw new RuntimeException('The transaction exceeds the available wallet balance.');
                }

                $update = $pdo->prepare('UPDATE customer_wallets SET balance = :balance WHERE id = :id');
                $update->execute([':balance' => $newBalance, ':id' => $walletId]);
                $reference = strtoupper(substr($type, 0, 3)) . '-' . strtoupper(bin2hex(random_bytes(12)));
                $ledger = $pdo->prepare('INSERT INTO wallet_transactions (wallet_id, type, amount, reference_number, payment_method, performed_by, balance_after, notes) VALUES (:wallet_id, :type, :amount, :reference, :payment_method, :user_id, :balance_after, :notes)');
                $ledger->execute([
                    ':wallet_id' => $walletId,
                    ':type' => $type,
                    ':amount' => $amount,
                    ':reference' => $reference,
                    ':payment_method' => $type === 'deposit' ? $method : null,
                    ':user_id' => (int) $_SESSION['user_id'],
                    ':balance_after' => $newBalance,
                    ':notes' => $notes !== '' ? $notes : ucfirst($type) . ($type === 'adjustment' ? ' (' . ($delta < 0 ? 'decrease' : 'increase') . ')' : ''),
                ]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'wallet_' . $type, 'wallet', 'Updated ' . $wallet['wallet_number'] . ' balance', $walletId);
                $pdo->commit();
                $message = 'Wallet transaction recorded. Reference: ' . $reference;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Wallet transaction failed: ' . $e->getMessage());
                    $error = 'The wallet transaction could not be saved. No changes were made.';
                } else {
                    $error = $e->getMessage();
                }
            }
        }
    }
}

$wallets = $pdo->query('SELECT w.id, w.wallet_number, w.balance, w.status, p.full_name AS patient_name, p.phone FROM customer_wallets w JOIN patients p ON p.id = w.patient_id ORDER BY w.created_at DESC')->fetchAll();
$patientsWithoutWallet = $pdo->query('SELECT p.id, p.full_name FROM patients p LEFT JOIN customer_wallets w ON w.patient_id = p.id WHERE w.id IS NULL ORDER BY p.full_name')->fetchAll();
$transactions = $pdo->query('SELECT wt.id, w.wallet_number, p.full_name AS patient_name, wt.type, wt.amount, wt.payment_method, wt.reference_number, wt.notes, wt.created_at, u.full_name AS staff_name FROM wallet_transactions wt JOIN customer_wallets w ON w.id = wt.wallet_id JOIN patients p ON p.id = w.patient_id LEFT JOIN users u ON u.id = wt.performed_by ORDER BY wt.created_at DESC LIMIT 50')->fetchAll();
function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Wallet Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <h1 class="h2 mb-0">Customer Wallet Management</h1>
        <a href="admin_dashboard.php" class="btn btn-dark">Dashboard</a>
    </div>
    <?php if ($message !== ''): ?><div class="alert alert-success"><?php echo h($message); ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo h($error); ?></div><?php endif; ?>

    <div class="row g-4 mb-4">
        <div class="col-lg-5">
            <section class="card shadow-sm mb-4">
                <div class="card-header bg-primary text-white"><strong>Create Customer Wallet</strong></div>
                <div class="card-body">
                    <?php if (!$patientsWithoutWallet): ?><p class="text-muted mb-0">Every customer currently has a wallet.</p><?php else: ?>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                            <input type="hidden" name="action" value="create_wallet">
                            <label class="form-label" for="patient_id">Customer</label>
                            <select class="form-select mb-3" id="patient_id" name="patient_id" required>
                                <option value="">Select customer</option>
                                <?php foreach ($patientsWithoutWallet as $patient): ?><option value="<?php echo (int) $patient['id']; ?>"><?php echo h($patient['full_name']); ?></option><?php endforeach; ?>
                            </select>
                            <button class="btn btn-primary w-100" type="submit">Create Wallet</button>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
            <section class="card shadow-sm">
                <div class="card-header bg-info text-white"><strong>Deposit / Withdraw / Adjust</strong></div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                        <input type="hidden" name="action" value="wallet_transaction">
                        <label class="form-label" for="wallet_id">Select Customer Wallet</label>
                        <select class="form-select mb-3" id="wallet_id" name="wallet_id" required>
                            <option value="">Select customer wallet</option>
                            <?php foreach ($wallets as $wallet): ?><option value="<?php echo (int) $wallet['id']; ?>"><?php echo h($wallet['patient_name'] . ' - ' . $wallet['wallet_number']); ?></option><?php endforeach; ?>
                        </select>
                        <label class="form-label" for="type">Transaction Method</label>
                        <select class="form-select mb-3" id="type" name="type" required>
                            <option value="deposit">Deposit</option><?php if ($canAdjustWallet): ?><option value="withdrawal">Withdrawal</option><option value="refund">Refund</option><option value="adjustment">Adjustment</option><?php endif; ?>
                        </select>
                        <label class="form-label" for="payment_method">Deposit method</label>
                        <select class="form-select mb-3" id="payment_method" name="payment_method">
                            <option value="cash">Cash</option><option value="card">Debit / credit card</option><option value="bank_transfer">Bank transfer</option>
                        </select>
                        <label class="form-label" for="amount">Amount</label>
                        <input class="form-control mb-3" id="amount" name="amount" type="number" min="0.01" step="0.01" required>
                        <label class="form-label" for="notes">Notes</label>
                        <textarea class="form-control mb-3" id="notes" name="notes" rows="2" maxlength="500"></textarea>
                        <button class="btn btn-success w-100" type="submit">Record Transaction</button>
                    </form>
                </div>
            </section>
        </div>
        <div class="col-lg-7">
            <section class="card shadow-sm h-100">
                <div class="card-header bg-dark text-white"><strong>Wallet Balances</strong></div>
                <div class="table-responsive"><table class="table table-striped mb-0">
                    <thead><tr><th>Customer</th><th>Wallet</th><th>Balance</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php if (!$wallets): ?><tr><td colspan="4" class="text-center text-muted py-3">No wallets available.</td></tr><?php endif; ?>
                    <?php foreach ($wallets as $wallet): ?>
                        <tr><td><?php echo h($wallet['patient_name']); ?><br><small class="text-muted"><?php echo h($wallet['phone'] ?? ''); ?></small></td><td><?php echo h($wallet['wallet_number']); ?></td><td><?php echo formatCurrency((float) $wallet['balance']); ?></td><td><?php echo h($wallet['status']); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </section>
        </div>
    </div>

    <section class="card shadow-sm">
        <div class="card-header bg-secondary text-white"><strong>Wallet Ledger</strong></div>
        <div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead><tr><th>Customer / Wallet</th><th>Type</th><th>Amount</th><th>Method</th><th>Reference</th><th>Staff</th><th>Notes</th><th>Date</th></tr></thead>
            <tbody>
            <?php if (!$transactions): ?><tr><td colspan="8" class="text-center text-muted py-3">No wallet transactions recorded.</td></tr><?php endif; ?>
            <?php foreach ($transactions as $transaction): ?>
                <tr><td><?php echo h($transaction['patient_name']); ?><br><small class="text-muted"><?php echo h($transaction['wallet_number']); ?></small></td><td><?php echo h($transaction['type']); ?></td><td><?php echo formatCurrency((float) $transaction['amount']); ?></td><td><?php echo h($transaction['payment_method'] ?? '—'); ?></td><td><?php echo h($transaction['reference_number']); ?></td><td><?php echo h($transaction['staff_name'] ?? '—'); ?></td><td><?php echo h($transaction['notes'] ?? ''); ?></td><td><?php echo h($transaction['created_at']); ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>
</main>
</body>
</html>
