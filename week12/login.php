<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_connect.php';

if (isset($_SESSION['user_id'])
    && $_SERVER['REQUEST_METHOD'] !== 'POST'
    && ($_GET['start'] ?? '') !== '1') {
    $currentUserStmt = $pdo->prepare('SELECT role, must_change_password FROM users WHERE id = :id LIMIT 1');
    $currentUserStmt->execute([':id' => (int) $_SESSION['user_id']]);
    $currentUser = $currentUserStmt->fetch();
    $currentRole = $currentUser['role'] ?? ($_SESSION['role'] ?? 'staff');
    $_SESSION['role'] = $currentRole;
    $_SESSION['must_change_password'] = $currentRole !== 'admin'
        && (int) ($currentUser['must_change_password'] ?? $_SESSION['must_change_password'] ?? 0) === 1;

    $redirectPage = !empty($_SESSION['must_change_password'])
        ? 'change_password.php'
        : (($currentRole === 'admin') ? 'admin_dashboard.php' : 'staff_dashboard.php');
    header('Location: ' . $redirectPage);
    exit();
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please try again.';
    } elseif ($email === '' || $password === '') {
        $error = 'Please provide both an email address and password.';
    } else {
        $stmt = $pdo->prepare('SELECT u.id, u.full_name, u.email, u.password_hash, u.role, u.status, u.must_change_password, r.name AS role_name, r.permissions FROM users u LEFT JOIN user_roles r ON r.id = u.role_id WHERE u.email = :email LIMIT 1');
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();

        if ($user && $user['status'] === 'active' && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $user['id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['role_name'] = $user['role_name'] ?? $user['role'];
            $_SESSION['permissions'] = json_decode((string) ($user['permissions'] ?? '[]'), true) ?: [];
            $_SESSION['must_change_password'] = $user['role'] !== 'admin'
                && (int) $user['must_change_password'] === 1;

            $redirectPage = $_SESSION['must_change_password']
                ? 'change_password.php'
                : (($user['role'] === 'admin') ? 'admin_dashboard.php' : 'staff_dashboard.php');
            header('Location: ' . $redirectPage);
            exit();
        }

        $error = 'Invalid email or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pharmacy Portal Login</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light d-flex align-items-center" style="min-height: 100vh;">
    <div class="container" style="max-width: 420px;">
        <div class="card border-0 shadow-sm">
            <div class="card-body p-4">
                <h3 class="text-center mb-4">Pharmacy Portal</h3>

                <?php if (!empty($error)): ?>
                    <div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php elseif (isset($_GET['error']) && $_GET['error'] === 'unauthorized'): ?>
                    <div class="alert alert-warning">Please login to access the system.</div>
                <?php elseif (isset($_GET['status']) && $_GET['status'] === 'password_updated'): ?>
                    <div class="alert alert-success">Password updated. Sign in with your new password.</div>
                <?php endif; ?>

                <form method="POST" action="login.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="mb-3">
                        <label class="form-label">Email Address</label>
                        <input type="email" name="email" class="form-control" required autofocus>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Password</label>
                        <input type="password" name="password" class="form-control" required>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Sign In</button>
                </form>

                <?php if ((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0): ?>
                    <hr>
                    <p class="small text-muted mb-0">No administrator is configured. <a href="setup_admin.php">Create the first administrator</a>.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>
