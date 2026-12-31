<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin']);
requirePermission('reports');
require_once __DIR__ . '/db_connect.php';

if (!columnExists($pdo, 'operating_expenses', 'submission_token')) {
    $pdo->exec('ALTER TABLE operating_expenses ADD COLUMN submission_token VARCHAR(64) NULL AFTER reference_number');
}
if (!indexExists($pdo, 'operating_expenses', 'uq_operating_expenses_submission_token')) {
    $pdo->exec('ALTER TABLE operating_expenses ADD UNIQUE INDEX uq_operating_expenses_submission_token (submission_token)');
}

function validExpenseDate(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

$error = '';
$message = '';
$startDate = (string) ($_GET['start_date'] ?? date('Y-m-01'));
$endDate = (string) ($_GET['end_date'] ?? date('Y-m-d'));
if (!validExpenseDate($startDate) || !validExpenseDate($endDate) || $startDate > $endDate
    || (strtotime($endDate) - strtotime($startDate)) > 366 * 86400) {
    http_response_code(400);
    exit('Select a valid date range.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } else {
        $token = strtolower(trim((string) ($_POST['submission_token'] ?? '')));
        $category = trim((string) ($_POST['category'] ?? ''));
        $amountRaw = trim((string) ($_POST['amount'] ?? ''));
        $amountCents = is_numeric($amountRaw) && is_finite((float) $amountRaw) ? (int) round((float) $amountRaw * 100) : 0;
        $description = trim((string) ($_POST['description'] ?? ''));
        $allowedCategories = ['rent', 'utilities', 'payroll', 'supplies', 'maintenance', 'other'];
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || !in_array($category, $allowedCategories, true)
            || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amountRaw)
            || !is_numeric($amountRaw) || !is_finite((float) $amountRaw) || $amountCents <= 0
            || (float) $amountRaw > 9999999999.99 || $description === '' || strlen($description) > 255) {
            $error = 'Enter a valid expense category, positive amount, and description.';
        } else {
            try {
                $pdo->beginTransaction();
                $duplicate = $pdo->prepare('SELECT id FROM operating_expenses WHERE submission_token = :token LIMIT 1');
                $duplicate->execute([':token' => $token]);
                if ($duplicate->fetchColumn()) {
                    $pdo->rollBack();
                    $message = 'This expense was already recorded.';
                } else {
                    $reference = 'EXP-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));
                    $insert = $pdo->prepare('INSERT INTO operating_expenses (reference_number, submission_token, category, amount, description, recorded_by) VALUES (:reference, :token, :category, :amount, :description, :user_id)');
                    $insert->execute([
                        ':reference' => $reference,
                        ':token' => $token,
                        ':category' => $category,
                        ':amount' => $amountCents / 100,
                        ':description' => $description,
                        ':user_id' => (int) $_SESSION['user_id'],
                    ]);
                    $expenseId = (int) $pdo->lastInsertId();
                    logActivity($pdo, (int) $_SESSION['user_id'], 'expense_recorded', 'operating_expense', $reference . ' ' . number_format((float) $amountRaw, 2), $expenseId);
                    $pdo->commit();
                    $message = 'Expense ' . $reference . ' recorded.';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException) {
                    error_log('Operating expense save failed: ' . $e->getMessage());
                    $error = 'The expense could not be saved.';
                } else {
                    $error = $e->getMessage();
                }
            }
        }
    }
}

$stmt = $pdo->prepare('SELECT e.reference_number, e.created_at, e.category, e.description, e.amount, u.full_name FROM operating_expenses e JOIN users u ON u.id = e.recorded_by WHERE e.created_at BETWEEN :start_date AND :end_date ORDER BY e.created_at DESC');
$stmt->execute([':start_date' => $startDate . ' 00:00:00', ':end_date' => $endDate . ' 23:59:59']);
$expenses = $stmt->fetchAll();
$totalStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM operating_expenses WHERE created_at BETWEEN :start_date AND :end_date');
$totalStmt->execute([':start_date' => $startDate . ' 00:00:00', ':end_date' => $endDate . ' 23:59:59']);
$totalExpenses = (float) $totalStmt->fetchColumn();
$token = bin2hex(random_bytes(32));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Operating Expenses</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>@media print { .no-print { display: none !important; } body { background: white !important; } }</style>
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 no-print"><h1 class="h2 mb-0">Operating Expenses</h1><div class="btn-group"><button class="btn btn-outline-dark" type="button" onclick="window.print()">Print</button><a class="btn btn-outline-secondary" href="admin_dashboard.php">Dashboard</a></div></div>
    <?php if ($message !== ''): ?><div class="alert alert-success no-print"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger no-print"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <section class="card shadow-sm mb-4 no-print">
        <div class="card-header"><strong>Record an expense</strong></div>
        <div class="card-body">
            <form method="post" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="submission_token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="col-md-3"><label class="form-label" for="category">Category</label><select class="form-select" id="category" name="category" required><?php foreach (['rent', 'utilities', 'payroll', 'supplies', 'maintenance', 'other'] as $category): ?><option value="<?php echo $category; ?>"><?php echo ucfirst($category); ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><label class="form-label" for="amount">Amount</label><input class="form-control" type="number" id="amount" name="amount" min="0.01" step="0.01" required></div>
                <div class="col-md-4"><label class="form-label" for="description">Description</label><input class="form-control" id="description" name="description" maxlength="255" required></div>
                <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100" type="submit">Save Expense</button></div>
            </form>
        </div>
    </section>
    <form method="get" class="card card-body mb-4 no-print"><div class="row g-3 align-items-end"><div class="col-md-4"><label class="form-label" for="start_date">From</label><input class="form-control" type="date" id="start_date" name="start_date" value="<?php echo htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8'); ?>" required></div><div class="col-md-4"><label class="form-label" for="end_date">To</label><input class="form-control" type="date" id="end_date" name="end_date" value="<?php echo htmlspecialchars($endDate, ENT_QUOTES, 'UTF-8'); ?>" required></div><div class="col-md-4"><button class="btn btn-outline-primary w-100" type="submit">Filter</button></div></div></form>
    <section class="card shadow-sm">
        <div class="card-header d-flex justify-content-between"><strong>Expense history</strong><strong>Total: <?php echo formatCurrency($totalExpenses); ?></strong></div>
        <div class="table-responsive"><table class="table table-striped mb-0"><thead><tr><th>Reference</th><th>Date</th><th>Category</th><th>Description</th><th>Recorded by</th><th class="text-end">Amount</th></tr></thead><tbody>
        <?php if (!$expenses): ?><tr><td colspan="6" class="text-center text-muted">No expenses in this date range.</td></tr><?php endif; ?>
        <?php foreach ($expenses as $expense): ?><tr><td><?php echo htmlspecialchars($expense['reference_number'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($expense['created_at'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars(ucfirst($expense['category']), ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($expense['description'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo htmlspecialchars($expense['full_name'], ENT_QUOTES, 'UTF-8'); ?></td><td class="text-end"><?php echo formatCurrency((float) $expense['amount']); ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </section>
</main>
</body>
</html>
