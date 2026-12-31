<?php
require_once __DIR__ . '/auth.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php?error=unauthorized');
    exit();
}

$error = '';
$userStmt = $pdo->prepare('SELECT id, role, password_hash, must_change_password, status FROM users WHERE id = :id LIMIT 1');
$userStmt->execute([':id' => (int) $_SESSION['user_id']]);
$user = $userStmt->fetch();
if (!$user || $user['status'] !== 'active') {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?error=unauthorized');
    exit();
}
if ($user['role'] === 'admin' && (int) $user['must_change_password'] === 1) {
    $_SESSION['must_change_password'] = false;
    header('Location: admin_dashboard.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmation = (string) ($_POST['password_confirm'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } elseif (!password_verify($currentPassword, $user['password_hash'])) {
        $error = 'The current password is incorrect.';
    } elseif (strlen($newPassword) < 12 || $newPassword !== $confirmation) {
        $error = 'Choose a matching password of at least 12 characters.';
    } elseif (hash_equals($currentPassword, $newPassword)) {
        $error = 'Choose a password different from your current password.';
    } else {
        try {
            $pdo->beginTransaction();
            $lockStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id AND status = "active" FOR UPDATE');
            $lockStmt->execute([':id' => (int) $_SESSION['user_id']]);
            $lockedUser = $lockStmt->fetch();
            if (!$lockedUser || !password_verify($currentPassword, $lockedUser['password_hash'])) {
                throw new RuntimeException('The current password changed. Please sign in again.');
            }
            $update = $pdo->prepare('UPDATE users SET password_hash = :password_hash, must_change_password = 0 WHERE id = :id');
            $update->execute([
                ':password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                ':id' => (int) $_SESSION['user_id'],
            ]);
            logActivity($pdo, (int) $_SESSION['user_id'], 'password_changed', 'staff', 'Changed account password');
            $pdo->commit();
            $_SESSION = [];
            session_regenerate_id(true);
            session_destroy();
            header('Location: login.php?status=password_updated');
            exit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException) {
                error_log('Password update failed: ' . $e->getMessage());
                $error = 'The password could not be updated. Please try again.';
            } else {
                $error = $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-5" style="max-width: 560px;">
    <section class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h3 mb-3">Change Password</h1>
            <?php if ((int) $user['must_change_password'] === 1): ?><p class="text-muted">Set a new password before continuing. Use a unique password of at least 12 characters.</p><?php endif; ?>
            <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <label class="form-label" for="current_password">Current password</label>
                <input class="form-control mb-3" id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                <label class="form-label" for="new_password">New password</label>
                <input class="form-control mb-3" id="new_password" name="new_password" type="password" minlength="12" autocomplete="new-password" required>
                <label class="form-label" for="password_confirm">Confirm new password</label>
                <input class="form-control mb-3" id="password_confirm" name="password_confirm" type="password" minlength="12" autocomplete="new-password" required>
                <button class="btn btn-primary w-100" type="submit">Update Password</button>
            </form>
        </div>
    </section>
</main>
</body>
</html>
